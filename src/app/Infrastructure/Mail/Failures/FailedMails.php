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
    private const int REASON_LENGTH = 500;

    private ?Job $job = null;

    /** @var list<EmailLog> */
    private array $waiting = [];

    /**
     * @param  Closure(): EmailLogRepositoryInterface  $logs  asked for when writing, never kept by a worker
     */
    public function __construct(private readonly Closure $logs) {}

    /**
     * A job run at once (`sync`) is never tried again, so it changes nothing.
     */
    public function jobStarted(string $connection, Job $job): void
    {
        if ($connection !== 'sync' && ! $this->job instanceof Job) {
            $this->job = $job;
            $this->waiting = [];
        }
    }

    public function jobEnded(Job $job, ?Throwable $exception): void
    {
        if ($job !== $this->job) {
            return;
        }

        $waiting = $this->waiting;
        $this->job = null;
        $this->waiting = [];

        $willBeTriedAgain = ! $job->hasFailed() && ($exception instanceof Throwable || $job->isReleased());

        if (! $willBeTriedAgain) {
            $this->write($waiting);
        }
    }

    /**
     * Never throws: whoever sent the mail must get the failure of the mail, not another one.
     */
    public function note(Email $message, string $mailer, Throwable $exception): void
    {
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
                    errorMessage: $this->reason($exception),
                );
            }

            if ($this->job instanceof Job) {
                $this->waiting = [...$this->waiting, ...$failed];

                return;
            }

            $this->writeOnceSettled($failed);
        } catch (Throwable $failure) {
            $this->warn($failure);
        }
    }

    /**
     * The failure usually undoes the transaction the mail was sent in, and the entry would go with it.
     *
     * @param  list<EmailLog>  $failed
     */
    private function writeOnceSettled(array $failed): void
    {
        $written = false;
        $write = function () use ($failed, &$written): void {
            if (! $written) {
                $written = true;
                $this->write($failed);
            }
        };

        DB::afterRollBack($write);
        DB::afterCommit($write);
    }

    /**
     * @param  list<EmailLog>  $failed
     */
    private function write(array $failed): void
    {
        foreach ($failed as $log) {
            try {
                DB::transaction(fn () => ($this->logs)()->save($log));
            } catch (Throwable $exception) {
                $this->warn($exception);
            }
        }
    }

    /**
     * What the mail service answered, without what may identify somebody or open a door: addresses, user
     * names and anything that looks like a key. Of any other error, only its class.
     */
    private function reason(Throwable $exception): string
    {
        if (! $exception instanceof TransportExceptionInterface) {
            return class_basename($exception);
        }

        $message = trim((string) strtok($exception->getMessage(), "\r\n"));
        $message = (string) preg_replace(
            ['/\S+@[\w.-]*\w/u', '/(username\s+)"[^"]*"/iu', '/(?=[A-Za-z_+\/=-]*\d)[\w+\/=-]{20,}/'],
            ['…', '$1"…"', '…'],
            $message,
        );

        return $message === '' ? class_basename($exception) : mb_substr($message, 0, self::REASON_LENGTH);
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
