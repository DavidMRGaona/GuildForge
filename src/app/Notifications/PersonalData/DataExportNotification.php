<?php

declare(strict_types=1);

namespace App\Notifications\PersonalData;

use App\Application\Mail\Contracts\HasMailCategory;
use App\Infrastructure\Mail\Preferences\CoreMailCategories;
use App\Notifications\Support\LiteralMailLine;
use Closure;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A mail about a copy of the person's data (core#1058): never the data, nor the file. Always sent, like
 * every security notice. Texts in personal_data.exports.mail.<type>.
 */
abstract class DataExportNotification extends Notification implements HasMailCategory, ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    protected const string TEXTS = 'personal_data.exports.mail.';

    public function __construct(
        protected readonly string $siteName,
    ) {}

    /** Key under personal_data.exports.mail: requested, ready, failed */
    abstract protected function type(): string;

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->subject(__(self::TEXTS.$this->type().'.subject', ['site' => $this->siteName]))
            ->line($this->text('body', ['site' => $this->siteName] + $this->values()));

        foreach ($this->extraLines() as $line) {
            $message->line($line);
        }

        return $message
            ->line(__(self::TEXTS.$this->notYouKey()))
            ->action(__(self::TEXTS.$this->actionKey()), $this->actionUrl());
    }

    public function mailCategory(): string
    {
        return CoreMailCategories::ACCOUNT_SECURITY;
    }

    /**
     * @param  array<string, string>  $values
     */
    protected function text(string $key, array $values = []): string|LiteralMailLine
    {
        return LiteralMailLine::of(fn (Closure $literal): string => (string) __(
            self::TEXTS.$this->type().'.'.$key,
            array_map(static fn (string $value): string => $literal($value), $values),
        ));
    }

    /**
     * What the body names besides the site.
     *
     * @return array<string, string>
     */
    protected function values(): array
    {
        return [];
    }

    /**
     * @return list<string|LiteralMailLine>
     */
    protected function extraLines(): array
    {
        return [];
    }

    protected function notYouKey(): string
    {
        return 'not_you';
    }

    protected function actionKey(): string
    {
        return 'action';
    }

    protected function actionUrl(): string
    {
        return route('profile.show');
    }
}
