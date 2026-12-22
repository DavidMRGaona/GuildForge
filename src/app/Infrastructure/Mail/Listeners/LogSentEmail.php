<?php

declare(strict_types=1);

namespace App\Infrastructure\Mail\Listeners;

use App\Domain\Mail\Entities\EmailLog;
use App\Domain\Mail\Repositories\EmailLogRepositoryInterface;
use App\Domain\Mail\ValueObjects\EmailLogId;
use DateTimeImmutable;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mime\Email;
use Throwable;

final readonly class LogSentEmail
{
    public function __construct(
        private EmailLogRepositoryInterface $repository,
    ) {}

    public function handle(MessageSent $event): void
    {
        $message = $event->sent->getOriginalMessage();

        if (! $message instanceof Email) {
            return;
        }

        $sender = $this->extractSender($message);
        // As long as its column: a subject with a long title in it must not leave the mail out of the log
        $subject = mb_substr($message->getSubject() ?? '', 0, 255);
        $mailer = $event->data['mailer'] ?? config('mail.default', 'smtp');

        $messageId = $this->providerMessageId($event, $message);

        foreach ($message->getTo() as $recipient) {
            $emailLog = EmailLog::createSent(
                id: EmailLogId::generate(),
                recipient: $recipient->getAddress(),
                sender: $sender,
                subject: $subject,
                mailer: is_string($mailer) ? $mailer : 'smtp',
                sentAt: new DateTimeImmutable,
                messageId: $messageId,
            );

            $this->record($emailLog);
        }
    }

    /**
     * The mail has already gone out: a failure to write it down is only told, never thrown, or the queue
     * would try again and send it twice (core#1107). In a savepoint, so that on PostgreSQL it does not
     * spoil the transaction the mail was sent in.
     */
    private function record(EmailLog $emailLog): void
    {
        $level = DB::transactionLevel();

        try {
            if ($level === 0) {
                $this->repository->save($emailLog);
            } else {
                DB::transaction(fn () => $this->repository->save($emailLog));
            }
        } catch (Throwable $exception) {
            // The transaction itself is gone (a lost connection): whoever opened it must not go on without it
            if (DB::transactionLevel() < $level) {
                throw $exception;
            }

            // Class and code only: the message of a failed query carries the address
            Log::warning('A mail was sent but could not be written down in the mail log.', [
                'exception' => $exception::class,
                'code' => $exception->getCode(),
            ]);
        }
    }

    /**
     * The identifier the provider gave when taking the mail, the one its bounce and complaint notices
     * name (core#1120). The transports of SES and Resend only leave it in a header; SMTP, in the sent message.
     */
    private function providerMessageId(MessageSent $event, Email $message): ?string
    {
        $headers = $message->getHeaders();
        $header = $headers->get('X-SES-Message-ID') ?? $headers->get('X-Resend-Email-ID');
        $id = $header?->getBodyAsString() ?? $event->sent->getMessageId();

        return $id === '' ? null : mb_substr($id, 0, 255);
    }

    private function extractSender(Email $message): ?string
    {
        $from = $message->getFrom();

        if ($from === []) {
            return null;
        }

        return $from[0]->getAddress();
    }
}
