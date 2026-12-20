<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Application\Mail\Content\DTOs\ResolvedMailContentDTO;
use App\Application\Mail\Content\Services\EditableMailContentInterface;
use App\Application\Mail\Contracts\HasMailCategory;
use App\Domain\Mail\Content\MailContentDocument;
use App\Infrastructure\Mail\Preferences\CoreMailCategories;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Notifications\EditableMails\WelcomeEditableMail;
use App\Notifications\Support\EditableMailMessage;
use App\Notifications\Support\LiteralMailLine;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The welcome mail. Editable from the panel (core#1005, WelcomeEditableMail): wherever the
 * association changed nothing it says what it always said.
 */
final class WelcomeNotification extends Notification implements HasMailCategory, ShouldQueue
{
    use Queueable;

    /** The panel's preview: this unsaved content (null: the original text) instead of the stored one */
    private bool $previewing = false;

    private ?MailContentDocument $previewDocument = null;

    public function __construct(
        private readonly string $appName,
    ) {}

    public static function preview(string $appName, ?MailContentDocument $document): self
    {
        $notification = new self($appName);
        $notification->previewing = true;
        $notification->previewDocument = $document;

        return $notification;
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        /** @var UserModel $notifiable */
        $loginUrl = route('login');
        $content = $this->content([
            'name' => $notifiable->name,
            'site' => $this->appName,
            'login_url' => $loginUrl,
            'profile_url' => route('profile.show'),
        ]);

        // The name is the one the person chose and the site's the association's: text, never Markdown
        $mail = LiteralMailLine::greeting(
            EditableMailMessage::subject(new MailMessage, $content, __('auth.welcome_subject', ['app' => $this->appName])),
            'auth.welcome_greeting',
            ['name' => $notifiable->name],
        );
        EditableMailMessage::body($mail, $content, fn (MailMessage $mail): MailMessage => $mail
            ->line(LiteralMailLine::translated('auth.welcome_line1', ['app' => $this->appName]))
            ->line(__('auth.welcome_line2')));
        EditableMailMessage::action($mail, $content, __('auth.welcome_action'), $loginUrl);
        EditableMailMessage::extraButtons($mail, $content);
        $mail->line(__('auth.welcome_preferences'));

        return EditableMailMessage::signOff($mail, $content, fn (MailMessage $mail): MailMessage => $mail
            ->line(LiteralMailLine::translated('auth.welcome_line3', ['app' => $this->appName])));
    }

    /**
     * @param  array<string, string|null>  $values
     */
    private function content(array $values): ResolvedMailContentDTO
    {
        $editable = app(EditableMailContentInterface::class);

        if (! $this->previewing) {
            return $editable->for(WelcomeEditableMail::KEY, $values);
        }

        return $this->previewDocument instanceof MailContentDocument
            ? $editable->resolve(WelcomeEditableMail::KEY, $this->previewDocument, $values)
            : ResolvedMailContentDTO::original();
    }

    public function mailCategory(): string
    {
        return CoreMailCategories::ACCOUNT;
    }
}
