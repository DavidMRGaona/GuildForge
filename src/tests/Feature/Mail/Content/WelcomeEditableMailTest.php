<?php

declare(strict_types=1);

namespace Tests\Feature\Mail\Content;

use App\Application\Mail\Content\Services\EditableMailRegistryInterface;
use App\Application\Mail\Content\Services\MailContentStoreInterface;
use App\Domain\Mail\Content\MailButton;
use App\Domain\Mail\Content\MailContentDocument;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Notifications\EditableMails\WelcomeEditableMail;
use App\Notifications\WelcomeNotification;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\Messages\MailMessage;
use Tests\TestCase;

final class WelcomeEditableMailTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string SITE = 'Asociación de ejemplo';

    public function test_registered_as_core_welcome(): void
    {
        $registration = $this->app->make(EditableMailRegistryInterface::class)->find(WelcomeEditableMail::KEY);

        $this->assertSame('core.welcome', $registration?->key);
        $this->assertNull($registration->module);
        $this->assertSame(WelcomeEditableMail::class, $registration->class);
    }

    public function test_not_customized_mail_is_unchanged(): void
    {
        $user = UserModel::factory()->create(['name' => 'John']);

        $sent = (new WelcomeNotification(self::SITE))->toMail($user);

        // What the mail was before it became editable
        $before = (new MailMessage)
            ->subject(__('auth.welcome_subject', ['app' => self::SITE]))
            ->greeting(__('auth.welcome_greeting', ['name' => 'John']))
            ->line(__('auth.welcome_line1', ['app' => self::SITE]))
            ->line(__('auth.welcome_line2'))
            ->action(__('auth.welcome_action'), route('login'))
            ->line(__('auth.welcome_preferences'))
            ->line(__('auth.welcome_line3', ['app' => self::SITE]));

        $this->assertSame($before->subject, $sent->subject);
        $this->assertSame((string) $before->render(), (string) $sent->render());
    }

    public function test_customized_subject_body_button_and_sign_off(): void
    {
        $this->app->make(MailContentStoreInterface::class)->save(WelcomeEditableMail::KEY, new MailContentDocument(
            subject: 'Ya eres parte de {{site}}, {{name}}',
            body: '<p>Lee las <a href="https://example.test/normas">normas</a> de <span data-type="mergeTag" data-id="site"></span>.</p>',
            signOff: 'Nos vemos en la próxima partida',
            mainButton: new MailButton('Completa tu cuenta', '{{profile_url}}'),
            extraButtons: [new MailButton('Canal de la asociación', 'https://chat.example.test/canal')],
            fingerprint: '',
        ));
        $user = UserModel::factory()->create(['name' => 'John']);

        $mail = (new WelcomeNotification(self::SITE))->toMail($user);
        $html = (string) $mail->render();
        $text = (string) $this->app->make(Markdown::class)->renderText((string) $mail->markdown, $mail->data());

        $this->assertSame('Ya eres parte de '.self::SITE.', John', $mail->subject);
        $this->assertStringContainsString('de '.self::SITE.'.', $html);
        $this->assertStringNotContainsString(__('auth.welcome_line2'), $html);
        $this->assertStringNotContainsString(__('auth.welcome_line3'), $html);
        $this->assertStringContainsString('Nos vemos en la próxima partida', $html);
        $this->assertStringContainsString('href="'.route('profile.show').'"', $html);
        $this->assertStringContainsString('https://chat.example.test/canal', $html);
        $this->assertStringContainsString('normas (https://example.test/normas)', $text);
    }

    public function test_preferences_line_and_greeting_stay(): void
    {
        $this->app->make(MailContentStoreInterface::class)->save(WelcomeEditableMail::KEY, new MailContentDocument(null, '', '', null, [], ''));
        $user = UserModel::factory()->create(['name' => 'John']);

        $html = (string) (new WelcomeNotification(self::SITE))->toMail($user)->render();

        $this->assertStringContainsString('¡Hola, John!', $html);
        $this->assertStringContainsString(__('auth.welcome_preferences'), $html);
        $this->assertStringContainsString(route('login'), $html);
        $this->assertStringNotContainsString(__('auth.welcome_line3'), $html);
    }

    public function test_preview_uses_sample_account_and_unsaved_content(): void
    {
        $mail = $this->app->make(WelcomeEditableMail::class);

        $original = (string) $mail->preview(null, null)->render();
        $changed = $mail->preview(new MailContentDocument('Asunto sin guardar', null, null, null, [], ''), null);

        $this->assertStringContainsString(__('auth.welcome_editable.sample_name'), $original);
        $this->assertSame('Asunto sin guardar', $changed->subject);
        $this->assertNull($this->app->make(MailContentStoreInterface::class)->find(WelcomeEditableMail::KEY));
    }

    public function test_default_body_shows_the_site_as_a_merge_tag(): void
    {
        $body = $this->app->make(WelcomeEditableMail::class)->defaultBody();

        $this->assertStringContainsString('<span data-type="mergeTag" data-id="site"></span>', $body);
        $this->assertStringNotContainsString(':app', $body);
    }
}
