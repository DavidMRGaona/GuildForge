<?php

declare(strict_types=1);

namespace App\Infrastructure\Mail\Failures;

use App\Domain\Mail\Entities\EmailLog;
use App\Domain\Mail\Repositories\EmailLogRepositoryInterface;
use App\Domain\Mail\ValueObjects\EmailLogId;
use Closure;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * Writes in the mail log the mails that could not be sent (core#1130). A queued mail is tried several
 * times: what fails in a job waits until that try ends, and counts only when there will be no other.
 * A singleton, since a worker runs many jobs in one process.
 */
final class FailedMails
{
    /**
     * The jobs under way, the last one on top: a job may run a worker of its own.
     *
     * @var list<array{job: Job, mails: list<EmailLog>}>
     */
    private array $jobs = [];

    /** @var array{message: Email, mailer: string}|null */
    private ?array $leaving = null;

    /**
     * @param  Closure(): EmailLogRepositoryInterface  $logs  asked for when writing, never kept by a worker
     */
    public function __construct(private readonly Closure $logs) {}

    /**
     * A job run at once (`sync`) is never tried again, so it changes nothing.
     */
    public function jobStarted(string $connection, Job $job): void
    {
        if ($connection !== 'sync') {
            $this->jobs[] = ['job' => $job, 'mails' => []];
        }
    }

    public function jobEnded(Job $job): void
    {
        $position = array_find_key($this->jobs, static fn (array $underWay): bool => $underWay['job'] === $job);

        if ($position === null) {
            return;
        }

        $mails = $this->jobs[$position]['mails'];
        // With it goes any other whose end was never told
        $this->jobs = array_slice($this->jobs, 0, $position);

        $willBeTriedAgain = $job->isReleased() && ! $job->hasFailed();

        if (! $willBeTriedAgain) {
            $this->write($mails);
        }
    }

    /**
     * The worker ends right after, without coming back from the mail it was sending.
     */
    public function jobTimedOut(Job $job): void
    {
        if (! $job->hasFailed()) {
            return;
        }

        $this->note((string) __('mail.failures.timed_out'));
        $this->jobEnded($job);
    }

    public function leaving(Email $message, string $mailer): void
    {
        $this->leaving = ['message' => $message, 'mailer' => $mailer];
    }

    public function left(): void
    {
        $this->leaving = null;
    }

    public function failed(Throwable $exception): void
    {
        $this->note($this->reason($exception));
    }

    /**
     * Never throws: whoever sent the mail must get the failure of the mail, not another one.
     */
    private function note(string $reason): void
    {
        if ($this->leaving === null) {
            return;
        }

        ['message' => $message, 'mailer' => $mailer] = $this->leaving;
        $this->leaving = null;

        try {
            $failed = [];

            foreach ($message->getTo() as $recipient) {
                $failed[] = EmailLog::createFailed(
                    id: EmailLogId::generate(),
                    recipient: $recipient->getAddress(),
                    sender: ($message->getFrom()[0] ?? null)?->getAddress(),
                    // As long as its column, like the mails that leave
                    subject: mb_substr($message->getSubject() ?? '', 0, 255),
                    mailer: $mailer,
                    errorMessage: $reason,
                );
            }

            $current = array_key_last($this->jobs);

            if ($current === null) {
                $this->writeOnceSettled($failed);

                return;
            }

            array_push($this->jobs[$current]['mails'], ...$failed);
        } catch (Throwable $failure) {
            $this->warn($failure);
        }
    }

    /**
     * The failure usually undoes the transactions the mail was sent in, and the entry would go with them.
     *
     * @param  list<EmailLog>  $failed
     */
    private function writeOnceSettled(array $failed): void
    {
        DB::afterRollBack(function () use ($failed): void {
            // Undone the outermost one, Laravel still keeps it while this runs: nothing can wait for it
            DB::transactionLevel() === 0 ? $this->write($failed) : $this->writeOnceSettled($failed);
        });
        DB::afterCommit(fn () => $this->write($failed));
    }

    /**
     * @param  list<EmailLog>  $failed
     */
    private function write(array $failed): void
    {
        foreach ($failed as $log) {
            try {
                // Within a transaction, a failure to write must not spoil it. Outside, one must not be opened:
                // ending it would run what waited for a transaction that was just undone
                $save = fn () => ($this->logs)()->save($log);
                DB::transactionLevel() === 0 ? $save() : DB::transaction($save);
            } catch (Throwable $exception) {
                $this->warn($exception);
            }
        }
    }

    /**
     * What the mail service answered; of any other error, only its class.
     */
    private function reason(Throwable $exception): string
    {
        $answer = $exception instanceof TransportExceptionInterface ? FailureReason::clean($exception->getMessage()) : null;

        return $answer ?? class_basename($exception);
    }

    private function warn(Throwable $exception): void
    {
        // Class and code only: the message of a failed query carries the address
        Log::warning('A mail could not be sent, nor written down as failed in the mail log.', [
            'exception' => $exception::class,
            'code' => $exception->getCode(),
        ]);
    }
}
