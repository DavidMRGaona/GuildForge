<?php

declare(strict_types=1);

namespace App\Infrastructure\AccountDeletion;

use App\Application\Mail\Services\MailTestServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\AccountDeletion\AccountDeletionRules;
use App\Domain\Mail\Enums\EmailStatus;
use App\Infrastructure\Persistence\Eloquent\Models\EmailLogModel;
use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * What can be known of whether a warning sent by mail reached anybody (core#1060). The provider says that one
 * bounced after taking it, perhaps at once: send it with no transaction open, or its row in the mail log is not
 * there for the bounce to find until the commit, and write down which row it is. Still, the row is written once
 * the provider has taken the mail: a bounce that came before that instant would be lost.
 */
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

    /** The row of the mail log with the last mail that left for that address since then: what becomes of it is told there. Null when it could not be written down */
    public function lastTo(string $address, DateTimeInterface $since): ?string
    {
        return EmailLogModel::query()->where('recipient', $address)->where('created_at', '>=', $this->timezone->toStorage($since))->latest()->orderByDesc('id')->value('id');
    }

    /**
     * Whether any of those mails, by their rows in the mail log, is known not to have bounced. A row that is no
     * longer there, or never was, shows nothing. Nor does one without the provider's identifier: a bounce finds
     * its row by it. Every mailer gives one, so it is missing only once the address was erased from the log
     * (EmailLogPersonalDataSource), which leaves the row as sent whatever comes later.
     *
     * @param  list<string>  $mails
     */
    public function anyArrived(array $mails): bool
    {
        return $mails !== [] && EmailLogModel::query()
            ->whereKey($mails)
            ->whereNotNull('message_id')
            ->whereNotIn('status', [EmailStatus::Bounced, EmailStatus::Failed])
            ->exists();
    }

    /** Whether a bounce of a mail sent then would be known by now: one without it has arrived, whatever the mail log keeps later */
    public function bounceWouldBeKnown(DateTimeInterface $sentAt): bool
    {
        return Carbon::instance($sentAt)->addDays(AccountDeletionRules::NOTICE_ARRIVED_AFTER_DAYS)->lte(Carbon::now()->startOfSecond());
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
