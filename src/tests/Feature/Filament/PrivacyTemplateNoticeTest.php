<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Application\Legal\Services\PrivacyPolicyTemplateInterface;
use App\Application\Legal\Services\RetentionLabelsInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Filament\Pages\Settings\LegalPagesSettings;
use App\Infrastructure\Impersonation\ImpersonationContext;
use App\Infrastructure\Legal\PrivacyPolicyTemplate;
use App\Infrastructure\Legal\PrivacyPolicyTemplateService;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\Authorization\CreatesUsersWithPermissions;
use Tests\TestCase;

/**
 * The notice of a newer privacy policy template on the legal pages settings (core#1061). The text
 * a site saved never changes by itself: not when the page opens, not when another tab is saved.
 */
final class PrivacyTemplateNoticeTest extends TestCase
{
    use CreatesUsersWithPermissions;
    use LazilyRefreshDatabase;

    private const string OWN_TEXT = '<p>Nuestra política, escrita por nosotros.</p>';

    private SettingsServiceInterface $settings;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
        $this->actingAs(UserModel::factory()->admin()->create());
        $this->settings = $this->app->make(SettingsServiceInterface::class);
    }

    private function saveOwnText(): void
    {
        $this->settings->set('legal_privacy_published', '1');
        $this->settings->set('legal_privacy_content', self::OWN_TEXT);
    }

    #[Test]
    public function a_site_with_its_own_text_saved_before_versions_sees_the_notice(): void
    {
        $this->saveOwnText();

        Livewire::test(LegalPagesSettings::class)
            ->assertSee('Hay una plantilla de política de privacidad más nueva')
            ->assertSee('Ver diferencias')
            ->assertSee('Mantener mi texto')
            ->assertSee('Aplicar la plantilla nueva');
    }

    #[Test]
    public function a_site_that_never_saved_a_text_sees_no_notice_and_the_form_offers_the_template(): void
    {
        $page = Livewire::test(LegalPagesSettings::class)
            ->assertDontSee('Hay una plantilla de política de privacidad más nueva');

        $this->assertStringContainsString('dudas razonables', json_encode($page->get('data.legal_privacy_content'), JSON_THROW_ON_ERROR));

        $this->assertNull($this->settings->getStored('legal_privacy_content'));
    }

    #[Test]
    public function opening_and_saving_the_page_leave_the_saved_text_and_versions_alone(): void
    {
        $this->saveOwnText();

        Livewire::test(LegalPagesSettings::class)
            ->assertSee('Mantener mi texto')
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertStringContainsString('Nuestra política, escrita por nosotros.', (string) $this->settings->getStored('legal_privacy_content'));
        $this->assertStringNotContainsString('copia de su DNI', (string) $this->settings->getStored('legal_privacy_content'));
        $this->assertNull($this->settings->getStored(PrivacyPolicyTemplateService::VERSION_KEY));
        $this->assertNull($this->settings->getStored(PrivacyPolicyTemplateService::DISMISSED_KEY));
    }

    #[Test]
    public function keeping_my_text_dismisses_the_notice_for_this_version(): void
    {
        $this->saveOwnText();

        Livewire::test(LegalPagesSettings::class)
            ->callAction(TestAction::make('keepMyPrivacyText')->schemaComponent(LegalPagesSettings::TEMPLATE_NOTICE_KEY))
            ->assertNotified('Se mantiene tu texto. No volveremos a avisarte de esta versión de la plantilla.');

        $this->assertSame((string) PrivacyPolicyTemplate::VERSION, $this->settings->getStored(PrivacyPolicyTemplateService::DISMISSED_KEY));
        $this->assertSame(self::OWN_TEXT, $this->settings->getStored('legal_privacy_content'));

        Livewire::test(LegalPagesSettings::class)->assertDontSee('Hay una plantilla de política de privacidad más nueva');
    }

    #[Test]
    public function applying_the_template_needs_the_box_and_only_fills_the_form(): void
    {
        $this->saveOwnText();

        $without = Livewire::test(LegalPagesSettings::class)
            ->callAction(TestAction::make('applyPrivacyTemplate')->schemaComponent(LegalPagesSettings::TEMPLATE_NOTICE_KEY), data: ['confirmation' => false])
            ->assertHasActionErrors(['confirmation']);

        $this->assertFalse($without->get('templateApplied'));
        $this->assertSame(self::OWN_TEXT, $this->settings->getStored('legal_privacy_content'));

        $page = Livewire::test(LegalPagesSettings::class);
        $page->callAction(TestAction::make('applyPrivacyTemplate')->schemaComponent(LegalPagesSettings::TEMPLATE_NOTICE_KEY), data: ['confirmation' => true])
            ->assertHasNoActionErrors()
            ->assertNotified('Plantilla aplicada, falta guardar')
            ->assertSee('todavía no está guardada');

        $this->assertTrue($page->get('templateApplied'));
        // Nothing stored yet
        $this->assertSame(self::OWN_TEXT, $this->settings->getStored('legal_privacy_content'));
        $this->assertNull($this->settings->getStored(PrivacyPolicyTemplateService::VERSION_KEY));
    }

    #[Test]
    public function saving_after_applying_stores_the_template_and_its_version(): void
    {
        $this->saveOwnText();

        Livewire::test(LegalPagesSettings::class)
            ->callAction(TestAction::make('applyPrivacyTemplate')->schemaComponent(LegalPagesSettings::TEMPLATE_NOTICE_KEY), data: ['confirmation' => true])
            ->call('save')
            ->assertHasNoFormErrors();

        $stored = (string) $this->settings->getStored('legal_privacy_content');
        $this->assertStringContainsString('Si tenemos dudas razonables sobre su identidad', $stored);
        $this->assertStringContainsString('{{plazo_socios}}', $stored);
        $this->assertSame((string) PrivacyPolicyTemplate::VERSION, $this->settings->getStored(PrivacyPolicyTemplateService::VERSION_KEY));

        Livewire::test(LegalPagesSettings::class)->assertDontSee('Hay una plantilla de política de privacidad más nueva');
    }

    #[Test]
    public function a_site_saving_the_text_the_form_offered_is_recorded_as_on_the_current_version(): void
    {
        Livewire::test(LegalPagesSettings::class)
            ->fillForm(['legal_privacy_published' => true])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame((string) PrivacyPolicyTemplate::VERSION, $this->settings->getStored(PrivacyPolicyTemplateService::VERSION_KEY));
    }

    #[Test]
    public function the_version_cannot_be_set_from_the_form(): void
    {
        $this->saveOwnText();

        Livewire::test(LegalPagesSettings::class)
            ->set('data.legal_privacy_template_version', '99')
            ->set('data.legal_privacy_template_dismissed', '99')
            ->call('save');

        $this->assertNull($this->settings->getStored(PrivacyPolicyTemplateService::VERSION_KEY));
        $this->assertNull($this->settings->getStored(PrivacyPolicyTemplateService::DISMISSED_KEY));

        // And the flag that says the template was applied is locked
        $this->expectException(CannotUpdateLockedPropertyException::class);
        Livewire::test(LegalPagesSettings::class)->set('templateApplied', true);
    }

    #[Test]
    public function the_differences_are_shown_as_escaped_text(): void
    {
        $this->settings->set('legal_privacy_content', '<p>&lt;script&gt;alert(1)&lt;/script&gt;</p><script>alert(2)</script><p onclick="x()">Texto</p>');

        // The action opens its modal; Filament draws modal content outside the component's own HTML
        Livewire::test(LegalPagesSettings::class)
            ->mountAction(TestAction::make('viewTemplateDifferences')->schemaComponent(LegalPagesSettings::TEMPLATE_NOTICE_KEY))
            ->assertHasNoErrors();

        $html = view('filament.pages.settings.privacy-template-differences', [
            'diff' => $this->app->make(PrivacyPolicyTemplateInterface::class)->diffWithSavedText(),
        ])->render();

        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('onclick', $html);
        $this->assertStringContainsString('Solo en tu texto', $html);
        $this->assertStringContainsString('Solo en la plantilla', $html);
    }

    #[Test]
    public function the_differences_view_says_so_when_only_formatting_differs(): void
    {
        $template = $this->app->make(PrivacyPolicyTemplateInterface::class);
        $this->settings->set('legal_privacy_content', str_replace('<em>/perfil</em>', '<a href="https://example.test/perfil">/perfil</a>', $template->content()));

        $html = view('filament.pages.settings.privacy-template-differences', ['diff' => $template->diffWithSavedText()])->render();

        $this->assertStringContainsString('solo cambian el formato o los enlaces', $html);
        $this->assertStringNotContainsString('data-testid="template-diff"', $html);
    }

    #[Test]
    public function the_actions_are_refused_while_impersonating_in_read_only_mode(): void
    {
        $this->saveOwnText();
        $this->impersonate(ImpersonationMode::ReadOnly);

        Livewire::test(LegalPagesSettings::class)
            ->callAction(TestAction::make('keepMyPrivacyText')->schemaComponent(LegalPagesSettings::TEMPLATE_NOTICE_KEY));

        $this->assertNull($this->settings->getStored(PrivacyPolicyTemplateService::DISMISSED_KEY));
    }

    #[Test]
    public function a_page_opened_before_somebody_applied_the_template_cannot_bring_back_the_old_text(): void
    {
        $this->saveOwnText();
        $stale = Livewire::test(LegalPagesSettings::class);

        // Another page applies the template and saves it
        Livewire::test(LegalPagesSettings::class)
            ->callAction(TestAction::make('applyPrivacyTemplate')->schemaComponent(LegalPagesSettings::TEMPLATE_NOTICE_KEY), data: ['confirmation' => true])
            ->call('save');
        $saved = (string) $this->settings->getStored('legal_privacy_content');
        $this->assertStringContainsString('dudas razonables', $saved);

        // The old page saves something else: refused, nothing written
        $stale->fillForm(['legal_entity_name' => 'Otro nombre'])
            ->call('save')
            ->assertNotified('No se ha guardado nada');

        $this->assertSame($saved, $this->settings->getStored('legal_privacy_content'));
        $this->assertNotSame('Otro nombre', $this->settings->getStored('legal_entity_name'));
        $this->assertSame((string) PrivacyPolicyTemplate::VERSION, $this->settings->getStored(PrivacyPolicyTemplateService::VERSION_KEY));
    }

    #[Test]
    public function a_page_opened_before_somebody_edited_the_text_cannot_overwrite_it(): void
    {
        $this->saveOwnText();
        $stale = Livewire::test(LegalPagesSettings::class);

        $this->settings->set('legal_privacy_content', '<p>Texto nuevo de otra persona</p>');

        $stale->call('save')->assertNotified('No se ha guardado nada');

        $this->assertSame('<p>Texto nuevo de otra persona</p>', $this->settings->getStored('legal_privacy_content'));
    }

    #[Test]
    public function saving_twice_on_the_same_page_is_not_refused(): void
    {
        $this->saveOwnText();

        Livewire::test(LegalPagesSettings::class)
            ->fillForm(['legal_entity_name' => 'Primero'])
            ->call('save')
            ->fillForm(['legal_entity_name' => 'Segundo'])
            ->call('save')
            ->assertNotNotified('No se ha guardado nada');

        $this->assertSame('Segundo', $this->settings->getStored('legal_entity_name'));
    }

    #[Test]
    public function keeping_my_text_does_not_make_the_page_stale(): void
    {
        $this->saveOwnText();

        Livewire::test(LegalPagesSettings::class)
            ->callAction(TestAction::make('keepMyPrivacyText')->schemaComponent(LegalPagesSettings::TEMPLATE_NOTICE_KEY))
            ->fillForm(['legal_entity_name' => 'Después'])
            ->call('save')
            ->assertNotNotified('No se ha guardado nada');

        $this->assertSame('Después', $this->settings->getStored('legal_entity_name'));
    }

    #[Test]
    public function changes_not_saved_in_other_tabs_survive_applying_the_template(): void
    {
        $this->saveOwnText();

        $page = Livewire::test(LegalPagesSettings::class)
            ->fillForm(['legal_entity_name' => 'Nombre sin guardar', 'legal_terms_content' => '<p>Términos sin guardar</p>'])
            ->callAction(TestAction::make('applyPrivacyTemplate')->schemaComponent(LegalPagesSettings::TEMPLATE_NOTICE_KEY), data: ['confirmation' => true]);

        $this->assertSame('Nombre sin guardar', $page->get('data.legal_entity_name'));
        $this->assertStringContainsString('Términos sin guardar', json_encode($page->get('data.legal_terms_content'), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $this->assertTrue($page->get('templateApplied'));

        $page->call('save');

        $this->assertSame('Nombre sin guardar', $this->settings->getStored('legal_entity_name'));
        $this->assertStringContainsString('Términos sin guardar', (string) $this->settings->getStored('legal_terms_content'));
    }

    #[Test]
    public function the_notice_comes_back_when_a_newer_version_arrives_after_keeping_the_text(): void
    {
        $this->saveOwnText();
        Livewire::test(LegalPagesSettings::class)
            ->callAction(TestAction::make('keepMyPrivacyText')->schemaComponent(LegalPagesSettings::TEMPLATE_NOTICE_KEY));
        Livewire::test(LegalPagesSettings::class)->assertDontSee('Hay una plantilla de política de privacidad más nueva');

        $this->app->instance(PrivacyPolicyTemplateInterface::class, new PrivacyPolicyTemplateService(
            $this->settings,
            $this->app->make(RetentionLabelsInterface::class),
            PrivacyPolicyTemplate::VERSION + 1,
        ));

        Livewire::test(LegalPagesSettings::class)->assertSee('Hay una plantilla de política de privacidad más nueva');
    }

    #[Test]
    public function applying_and_saving_are_refused_when_only_looking_and_leave_nothing_behind(): void
    {
        $this->saveOwnText();
        $this->impersonate(ImpersonationMode::ReadOnly);

        $page = Livewire::test(LegalPagesSettings::class)
            ->callAction(TestAction::make('applyPrivacyTemplate')->schemaComponent(LegalPagesSettings::TEMPLATE_NOTICE_KEY), data: ['confirmation' => true]);

        $this->assertFalse($page->get('templateApplied'));

        $page->call('save');

        $this->assertSame(self::OWN_TEXT, $this->settings->getStored('legal_privacy_content'));
        $this->assertNull($this->settings->getStored(PrivacyPolicyTemplateService::VERSION_KEY));
    }

    #[Test]
    public function applying_and_saving_run_when_simulating(): void
    {
        $this->saveOwnText();
        $this->impersonate(ImpersonationMode::Simulate);

        // The safety net that undoes the request is the middleware's: here the page itself is not refused
        $page = Livewire::test(LegalPagesSettings::class)
            ->callAction(TestAction::make('applyPrivacyTemplate')->schemaComponent(LegalPagesSettings::TEMPLATE_NOTICE_KEY), data: ['confirmation' => true]);

        $this->assertTrue($page->get('templateApplied'));
    }

    private function impersonate(ImpersonationMode $mode): void
    {
        $admin = UserModel::factory()->admin()->create();
        $target = $this->editorWithPermissions(['pages.manage']);
        $this->actingAs($target);
        app(ImpersonationContext::class)->activate($admin, $target, $mode, 'log-id');
    }
}
