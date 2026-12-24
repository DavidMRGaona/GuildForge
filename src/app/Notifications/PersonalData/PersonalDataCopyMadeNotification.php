<?php

declare(strict_types=1);

namespace App\Notifications\PersonalData;

use App\Application\Mail\Contracts\HasMailCategory;
use App\Application\Services\TimezoneServiceInterface;
use App\Infrastructure\Mail\Preferences\CoreMailCategories;
use App\Notifications\Support\LiteralMailLine;
use Closure;
use DateTimeImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * «Hemos preparado una copia de tus datos» (core#1059): to the address the data is of, so whoever did not
 * ask for it learns that somebody did in their name. Never the data, nor who made the copy.
 */
final class PersonalDataCopyMadeNotification extends Notification implements HasMailCategory, ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    private const string TEXTS = 'personal_data.requests.mail.';

    /**
     * @param  string  $madeAt  ISO 8601 instant, shown in the display zone
     */
    public function __construct(
        private readonly string $siteName,
        private readonly string $madeAt,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__(self::TEXTS.'subject', ['site' => $this->siteName]))
            ->line(LiteralMailLine::of(fn (Closure $literal): string => (string) __(self::TEXTS.'body', [
                'site' => $literal($this->siteName),
                'when' => app(TimezoneServiceInterface::class)->format(new DateTimeImmutable($this->madeAt)),
            ])))
            ->line(__(self::TEXTS.'not_you'));
    }

    public function mailCategory(): string
    {
        return CoreMailCategories::ACCOUNT_SECURITY;
    }
}
