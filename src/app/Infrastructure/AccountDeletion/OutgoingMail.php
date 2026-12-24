<?php

declare(strict_types=1);

namespace App\Infrastructure\AccountDeletion;

use App\Application\Mail\Services\MailTestServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Mail\Enums\EmailStatus;
use App\Infrastructure\Persistence\Eloquent\Models\EmailLogModel;
use DateTimeInterface;

/** What can be known of whether a warning sent by mail reached anybody (core#1060) */
final readonly class OutgoingMail
{
    public function __construct(
        private MailTestServiceInterface $mail,
        private TimezoneServiceInterface $timezone,
    ) {}

    /** Whether a mail sent now would leave at all */
    public function leaves(): bool
    {
        // The `log` mailer writes mails down and sends none, but answers as if it did
        return config('mail.default') !== 'log' && $this->mail->whyMailWouldNotLeave() === null;
    }

    /**
     * Whether the provider said that a mail to that address did not arrive, the one sent then or any later.
     * It says so after taking it, so it is only known afterwards, and the mail log forgets after a while.
     */
    public function didNotArrive(string $address, DateTimeInterface $sentAt): bool
    {
        return EmailLogModel::query()
            ->where('recipient', $address)
            ->whereIn('status', [EmailStatus::Bounced, EmailStatus::Failed])
            ->where('created_at', '>=', $this->timezone->toStorage($sentAt))
            ->exists();
    }
}
