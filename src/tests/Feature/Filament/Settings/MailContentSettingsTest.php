<?php

declare(strict_types=1);

namespace Tests\Feature\Filament\Settings;

use App\Application\Mail\Content\Contracts\EditableMailInterface;
use App\Application\Mail\Content\MailContentFingerprint;
use App\Application\Mail\Content\Services\EditableMailRegistryInterface;
use App\Application\Mail\Content\Services\MailContentStoreInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Mail\Content\MailButton;
use App\Domain\Mail\Content\MailContentDocument;
use App\Filament\Clusters\SettingsCluster;
use App\Filament\Pages\Settings\MailContentSettings;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Mail\MailContentTestMail;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Livewire\Component;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\Authorization\CreatesUsersWithPermissions;
use Tests\Support\Mail\Content\FakeEditableMail;
use Tests\TestCase;

final class MailContentSettingsTest extends TestCase
{
    use CreatesUsersWithPermissions;
    use LazilyRefreshDatabase;

    private const string KEY = 'example-module.reminder';

    private UserModel $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $mail = new class extends FakeEditableMail
        {
            public function variants(): array
            {
                return ['account' => 'Con cuenta', 'guest' => 'Invitado'];
            }
        };
        $this->app->bind('page-test-mail', static fn (): EditableMailInterface => $mail);
        $this->app->make(EditableMailRegistryInterface::class)->register('page-test-mail', 'example-module');

        $this->manager = $this->editorWithPermissions(['mail.manage_content']);
        $this->actingAs($this->manager);
    }

    public function test_cluster_slug_sort_and_label(): void
    {
        $this->assertSame(SettingsCluster::class, MailContentSettings::getCluster());
        $this->assertSame(25, MailContentSettings::getNavigationSort());
        $this->assertSame('Contenido de los correos', MailContentSettings::getNavigationLabel());
        $this->assertStringEndsWith('/admin/configuracion/contenido-de-los-correos', MailContentSettings::getUrl());
    }

    public function test_403_without_permission(): void
    {
        $this->actingAs(UserModel::factory()->editor()->create());

        $this->get(MailContentSettings::getUrl())->assertForbidden();
    }

    public function test_lists_mails_grouped_with_status(): void
    {
        $this->get(MailContentSettings::getUrl())
            ->assertOk()
            ->assertSee('Recordatorio de ejemplo')
            ->assertSee('Un correo para las pruebas.')
            ->assertSee('Original');

        $this->store(new MailContentDocument('Hola', null, null, null, [], $this->fingerprint()));

        $this->get(MailContentSettings::getUrl())->assertSee('Personalizado');
    }

    public function test_review_badge_when_default_changed(): void
    {
        $this->store(new MailContentDocument('Hola', null, null, null, [], 'old'));

        $this->get(MailContentSettings::getUrl())->assertSee('Revisar');
        $this->get(MailContentSettings::getUrl(['correo' => self::KEY]))->assertSee('El texto original ha cambiado desde que lo personalizaste');
    }

    public function test_an_unknown_mail_shows_the_list(): void
    {
        $this->page('example-module.unknown')->assertSet('mail', null);
    }

    public function test_form_is_prefilled_with_defaults(): void
    {
        $this->page()->assertFormSet([
            'subject' => 'Recordatorio para {{name}}',
            'sign_off' => 'Hasta pronto.',
            'main_button_label' => 'Ver el evento',
            'main_button_url' => '{{event_url}}',
        ]);
    }

    public function test_saving_stores_document_with_fingerprint(): void
    {
        $this->page()
            ->fillForm([
                'subject' => 'Te esperamos, {{name}}',
                'sign_off' => 'Un abrazo',
                'extra_buttons' => [['label' => 'Normas', 'url' => '/normas']],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $stored = $this->app->make(MailContentStoreInterface::class)->find(self::KEY);
        $this->assertSame('Te esperamos, {{name}}', $stored?->subject);
        $this->assertSame('Un abrazo', $stored->signOff);
        $this->assertEquals([new MailButton('Normas', '/normas')], $stored->extraButtons);
        $this->assertSame($this->fingerprint(), $stored->fingerprint);
    }

    public function test_saving_defaults_keeps_original(): void
    {
        $this->store(new MailContentDocument('Hola', null, null, null, [], $this->fingerprint()));
        $page = $this->page()->fillForm(['subject' => 'Recordatorio para {{name}}']);

        $page->call('save')->assertHasNoFormErrors();

        $this->assertNull($this->app->make(MailContentStoreInterface::class)->find(self::KEY));
        $this->get(MailContentSettings::getUrl())->assertSee('Original')->assertDontSee('Personalizado');
    }

    public function test_a_blank_subject_is_refused(): void
    {
        $this->page()->fillForm(['subject' => ''])->call('save')->assertHasFormErrors(['subject']);
    }

    public function test_review_notice_shows_the_placeholders_of_the_original(): void
    {
        $this->app->make(MailContentStoreInterface::class)->save('core.welcome', new MailContentDocument('Hola', null, null, null, [], 'old'));

        $this->get(MailContentSettings::getUrl(['correo' => 'core.welcome']))
            ->assertSee(__('auth.welcome_line1', ['app' => '{{site}}']));
    }

    public function test_saving_the_welcome_untouched_keeps_it_original(): void
    {
        Livewire::withQueryParams(['correo' => 'core.welcome'])
            ->test(MailContentSettings::class)
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNull($this->app->make(MailContentStoreInterface::class)->find('core.welcome'));
    }

    public function test_unknown_placeholder_is_rejected_on_its_field(): void
    {
        $this->page()
            ->fillForm(['subject' => 'Hola {{nombre}}'])
            ->call('save')
            ->assertHasFormErrors(['subject']);

        $this->assertNull($this->app->make(MailContentStoreInterface::class)->find(self::KEY));
    }

    public function test_bad_button_target_is_rejected(): void
    {
        $this->page()
            ->fillForm(['main_button_url' => 'javascript:alert(1)'])
            ->call('save')
            ->assertHasFormErrors(['main_button_url']);
    }

    public function test_preview_renders_unsaved_form_state_for_each_variant(): void
    {
        $page = $this->page()
            ->fillForm(['subject' => 'Sin guardar'])
            ->mountAction('preview');

        $previews = $page->get('previews');
        $this->assertCount(2, $previews);
        $this->assertStringContainsString('Línea con datos.', $previews[0]['html']);
        $this->assertStringNotContainsString('[if BLOCK]', $previews[0]['html']);
        $this->assertStringNotContainsString('# ', strip_tags($previews[0]['html']));
        $this->assertSame('Invitado', $previews[1]['label']);
        $this->assertNull($this->app->make(MailContentStoreInterface::class)->find(self::KEY));
    }

    public function test_preview_keeps_the_original_lines_while_untouched(): void
    {
        $previews = $this->page()->mountAction('preview')->get('previews');

        $this->assertStringContainsString('Primera línea genérica.', $previews[0]['html']);
    }

    public function test_preview_shows_the_body_being_edited(): void
    {
        $page = $this->page();
        $page->set('data.body', $this->editorDocument('Paga por transferencia, '));

        $previews = $page->mountAction('preview')->get('previews');

        $this->assertStringContainsString('Paga por transferencia, Ana', $previews[0]['html']);
        $this->assertStringNotContainsString('Primera línea genérica.', $previews[0]['html']);
    }

    public function test_send_test_mail_goes_to_current_user(): void
    {
        Mail::fake();

        $this->page()->fillForm(['subject' => 'Probando'])->callAction('sendTest');

        Mail::assertSent(MailContentTestMail::class, fn (MailContentTestMail $mail): bool => $mail->hasTo($this->manager->email)
            && str_contains((string) $mail->subject, 'Probando'));
    }

    public function test_the_test_mail_is_not_said_to_be_sent_when_mail_is_turned_off(): void
    {
        $this->app->make(SettingsServiceInterface::class)->set('mail_enabled', '0');
        Mail::fake();

        $this->page()->fillForm(['subject' => 'Probando'])->callAction('sendTest')
            ->assertNotified(__('filament.mail_content.actions.send_failed'));

        Mail::assertNothingSent();
    }

    public function test_reset_needs_confirmation_and_removes_document(): void
    {
        $this->store(new MailContentDocument('Hola', null, null, null, [], $this->fingerprint()));

        $this->page()->callAction('reset', data: ['confirmation' => false])->assertHasActionErrors(['confirmation']);
        $this->assertNotNull($this->app->make(MailContentStoreInterface::class)->find(self::KEY));

        $this->page()->callAction('reset', data: ['confirmation' => true])->assertHasNoActionErrors();
        $this->assertNull($this->app->make(MailContentStoreInterface::class)->find(self::KEY));
    }

    public function test_reset_is_hidden_while_not_customized(): void
    {
        $this->page()->assertActionHidden('reset');
    }

    public function test_save_logs_actor_and_key_only(): void
    {
        $log = Log::spy();

        $this->page()->fillForm(['subject' => 'Secreto de la asociación'])->call('save');

        $log->shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => $context === [
            'actor_id' => $this->manager->id,
            'mail_key' => self::KEY,
        ])->once();
    }

    public function test_save_needs_the_permission(): void
    {
        $page = $this->page();
        $this->actingAs(UserModel::factory()->editor()->create());

        $page->call('save')->assertForbidden();
    }

    /**
     * @return Testable<Component>
     */
    private function page(string $key = self::KEY): Testable
    {
        return Livewire::withQueryParams(['correo' => $key])->test(MailContentSettings::class);
    }

    /**
     * What the rich editor holds while it is being edited: a document, not HTML.
     *
     * @return array<string, mixed>
     */
    private function editorDocument(string $text): array
    {
        return ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => $text],
            ['type' => 'mergeTag', 'attrs' => ['id' => 'name']],
        ]]]];
    }

    private function store(MailContentDocument $document): void
    {
        $this->app->make(MailContentStoreInterface::class)->save(self::KEY, $document);
    }

    private function fingerprint(): string
    {
        $mail = $this->app->make(EditableMailRegistryInterface::class)->build(self::KEY);
        $this->assertNotNull($mail);

        return MailContentFingerprint::of($mail);
    }
}
