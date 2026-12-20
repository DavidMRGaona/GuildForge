<?php

declare(strict_types=1);

namespace App\Notifications\EditableMails;

use App\Application\Services\SiteBrandingServiceInterface;
use App\Application\Mail\Content\Contracts\EditableMailInterface;
use App\Application\Mail\Content\DTOs\EditableMailSlotsDTO;
use App\Application\Mail\Content\DTOs\MailPlaceholderDTO;
use App\Domain\Mail\Content\MailButton;
use App\Domain\Mail\Content\MailContentDocument;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Notifications\WelcomeNotification;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * The welcome mail as an editable mail (core#1005): the association may change its subject, its
 * two general lines, its closing line and its button, and add buttons of its own. The greeting and
 * the line about mail preferences stay.
 */
final readonly class WelcomeEditableMail implements EditableMailInterface
{
    public const string KEY = 'core.welcome';

    private const string SITE_TOKEN = "\u{E000}site\u{E000}";

    public function __construct(
        private SiteBrandingServiceInterface $branding,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return __('auth.welcome_editable.label');
    }

    public function description(): string
    {
        return __('auth.welcome_editable.description');
    }

    public function placeholders(): array
    {
        return [
            new MailPlaceholderDTO('name', __('auth.welcome_editable.placeholders.name')),
            new MailPlaceholderDTO('site', __('auth.welcome_editable.placeholders.site')),
            new MailPlaceholderDTO('login_url', __('auth.welcome_editable.placeholders.login_url'), isLink: true),
            new MailPlaceholderDTO('profile_url', __('auth.welcome_editable.placeholders.profile_url'), isLink: true),
        ];
    }

    public function slots(): EditableMailSlotsDTO
    {
        return new EditableMailSlotsDTO(subject: true, body: true, signOff: true, mainButton: true, extraButtons: true);
    }

    public function defaultSubject(): string
    {
        return __('auth.welcome_subject', ['app' => '{{site}}']);
    }

    public function defaultBody(): string
    {
        $paragraphs = [__('auth.welcome_line1', ['app' => self::SITE_TOKEN]), __('auth.welcome_line2')];

        return implode('', array_map(
            static fn (string $line): string => '<p>'.str_replace(e(self::SITE_TOKEN), '<span data-type="mergeTag" data-id="site"></span>', e($line)).'</p>',
            $paragraphs,
        ));
    }

    public function defaultSignOff(): string
    {
        return __('auth.welcome_line3', ['app' => '{{site}}']);
    }

    public function defaultMainButton(): ?MailButton
    {
        return new MailButton(__('auth.welcome_action'), '{{login_url}}');
    }

    public function variants(): array
    {
        return [];
    }

    public function preview(?MailContentDocument $document, ?string $variant): MailMessage
    {
        $account = (new UserModel)->forceFill(['name' => __('auth.welcome_editable.sample_name')]);

        return WelcomeNotification::preview($this->branding->siteName(), $document)->toMail($account);
    }
}
