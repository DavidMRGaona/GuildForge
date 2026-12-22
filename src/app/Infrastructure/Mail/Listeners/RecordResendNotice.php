<?php

declare(strict_types=1);

namespace App\Infrastructure\Mail\Listeners;

use App\Domain\Mail\Enums\EmailStatus;
use App\Domain\Mail\Repositories\EmailLogRepositoryInterface;
use Resend\Laravel\Events\EmailBounced;
use Resend\Laravel\Events\EmailComplained;
use Resend\Laravel\Events\EmailSuppressed;

/**
 * Writes in the mail log what Resend tells about a mail (core#1127). The notice of a mail this site does not
 * know is no error: one Resend account may serve several sites, and all of them hear about every mail.
 */
final readonly class RecordResendNotice
{
    public function __construct(
        private EmailLogRepositoryInterface $emailLogs,
    ) {}

    public function handle(EmailBounced|EmailComplained|EmailSuppressed $event): void
    {
        $data = $event->payload['data'] ?? null;
        $messageId = is_array($data) ? $data['email_id'] ?? null : null;

        if (! is_array($data) || ! is_string($messageId) || $messageId === '') {
            return;
        }

        // An address Resend no longer sends to, because it bounced before, did not get this mail either
        $status = $event instanceof EmailComplained ? EmailStatus::Complained : EmailStatus::Bounced;

        $this->emailLogs->updateStatusByMessageId($messageId, $status, $this->addresses($data['to'] ?? null));
    }

    /**
     * @return list<string>
     */
    private function addresses(mixed $recipients): array
    {
        if (! is_array($recipients)) {
            return [];
        }

        // Alone or after a name: `Ana <ana@example.com>`
        return array_map(
            static fn (string $recipient): string => preg_match('/<([^<>]+)>\s*\z/', $recipient, $matches) === 1 ? $matches[1] : trim($recipient),
            array_values(array_filter($recipients, is_string(...))),
        );
    }
}
