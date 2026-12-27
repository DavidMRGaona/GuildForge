<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Legal\DTOs\LegalTemplateApplicationDTO;
use App\Application\Legal\Services\LegalTemplatesInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Domain\Legal\Enums\LegalTemplateState;
use App\Filament\Pages\Settings\LegalPagesSettings;
use App\Infrastructure\Legal\Templates\LegalTemplateCatalog;
use App\Infrastructure\Persistence\Eloquent\Models\LegalPageVersionModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleComponents\Checksum;
use Livewire\Mechanisms\HandleComponents\HandleComponents;
use Mockery;
use RuntimeException;
use Tests\TestCase;

/**
 * The templates of the legal pages on «Páginas legales» (core#1307): the notice, the comparison, applying and keeping.
 */
final class LegalTemplatesPageTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string PAGE = 'terminos-y-condiciones';

    private const string OWN = '<p>Nuestras condiciones</p>';

    private UserModel $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = UserModel::factory()->admin()->create();
        $this->actingAs($this->admin);
    }

    public function test_a_site_with_no_text_sees_nothing_of_it(): void
    {
        Livewire::test(LegalPagesSettings::class)
            ->assertDontSee('Plantilla de la web')
            ->assertActionDoesNotExist($this->action('apply'));

        $this->assertNull(LegalPagesSettings::getNavigationBadge());
    }

    public function test_it_says_what_it_knows_of_each_text_and_no_more(): void
    {
        $this->settings()->set('legal_terms_content', self::OWN);
        $this->settings()->set('legal_notice_content', (string) $this->templates()->content('aviso-legal'));

        Livewire::test(LegalPagesSettings::class)
            ->assertSee('no consta de cuál salió')
            ->assertSee('Plantilla sin revisar')
            ->assertSee('dice lo mismo que la plantilla')
            ->assertActionVisible($this->action('compare'))
            ->assertActionVisible($this->action('apply'))
            ->assertActionVisible($this->action('keep'))
            // Nothing to do with the one that is up to date
            ->assertActionDoesNotExist($this->action('compare', 'aviso-legal'))
            ->assertActionDoesNotExist($this->action('apply', 'aviso-legal'))
            ->assertActionDoesNotExist($this->action('keep', 'aviso-legal'));
    }

    public function test_an_old_template_is_told_as_such(): void
    {
        $this->settings()->set('legal_terms_content', (string) file_get_contents(base_path('tests/Fixtures/legal/terms-2026-12-22.html')));

        Livewire::test(LegalPagesSettings::class)->assertSee('es el de una plantilla anterior');
    }

    public function test_the_comparison_shows_both_texts_as_the_page_would(): void
    {
        $this->settings()->set('legal_entity_name', 'Asociación Dados');
        $this->settings()->set('legal_terms_content', '<p>Somos {{nombre}} y basta</p>');

        Livewire::test(LegalPagesSettings::class)
            ->mountAction($this->action('compare'))
            ->assertMountedActionModalSee(['Somos Asociación Dados y basta', 'Solo en tu texto', 'Solo en la plantilla', 'también le dice el motivo, por correo.'])
            ->assertMountedActionModalDontSee('{{nombre}}');
    }

    public function test_applying_needs_the_box(): void
    {
        $this->settings()->set('legal_terms_content', self::OWN);

        Livewire::test(LegalPagesSettings::class)
            ->callAction($this->action('apply'), ['confirmation' => false])
            ->assertHasActionErrors(['confirmation']);

        $this->assertSame(self::OWN, $this->settings()->getStored('legal_terms_content'));
        $this->assertSame(0, LegalPageVersionModel::query()->count());
    }

    public function test_applying_changes_that_page_alone_and_leaves_the_rest_of_the_form(): void
    {
        $this->settings()->set('legal_terms_content', self::OWN);
        $this->settings()->set('legal_terms_published', '1');
        $this->settings()->set('legal_notice_content', '<p>Nuestro aviso</p>');

        $page = Livewire::test(LegalPagesSettings::class)
            ->fillForm(['legal_entity_phone' => '600 111 222', 'legal_notice_content' => '<p>Aviso a medias</p>'])
            ->callAction($this->action('apply'), ['confirmation' => true])
            ->assertHasNoActionErrors()
            ->assertNotified('Plantilla aplicada')
            ->assertDispatched('refresh-sidebar')
            ->assertFormSet(['legal_entity_phone' => '600 111 222'])
            ->assertActionDoesNotExist($this->action('apply'));

        $this->assertSame($this->templates()->content(self::PAGE), $this->settings()->getStored('legal_terms_content'));
        $this->assertSame('<p>Nuestro aviso</p>', $this->settings()->getStored('legal_notice_content'));
        $this->assertNull($this->settings()->getStored('legal_entity_phone'));
        $applied = LegalPageVersionModel::query()->where('reason', 'template_applied')->sole();
        $this->assertSame((string) $this->admin->id, $applied->changed_by);

        // What was left unsaved is saved afterwards, and the template stays as it was applied
        $page->call('save')->assertHasNoFormErrors();
        $this->assertSame('<p>Aviso a medias</p>', $this->settings()->getStored('legal_notice_content'));
        $this->assertSame('600 111 222', $this->settings()->getStored('legal_entity_phone'));
        $this->assertSame($this->templates()->content(self::PAGE), $this->settings()->getStored('legal_terms_content'));
        $this->assertSame(LegalTemplateState::Current, $this->templates()->status(self::PAGE)?->state);
    }

    public function test_the_dialog_says_that_what_is_not_saved_in_that_editor_is_lost(): void
    {
        $this->settings()->set('legal_terms_content', self::OWN);
        $lost = 'Lo que has escrito en este editor sin guardar se pierde.';

        Livewire::test(LegalPagesSettings::class)
            ->mountAction($this->action('apply'))
            ->assertMountedActionModalDontSee($lost)
            ->unmountAction()
            ->fillForm(['legal_terms_content' => '<p>A medias</p>'])
            ->mountAction($this->action('apply'))
            ->assertMountedActionModalSee($lost);
    }

    public function test_a_change_somebody_made_to_another_page_is_still_found_out_after_applying(): void
    {
        $this->settings()->set('legal_terms_content', self::OWN);
        $this->settings()->set('legal_notice_content', '<p>Nuestro aviso</p>');
        $page = Livewire::test(LegalPagesSettings::class);
        $this->settings()->set('legal_notice_content', '<p>Aviso de otra persona</p>');

        $page->callAction($this->action('apply'), ['confirmation' => true])->assertNotified('Plantilla aplicada');
        $page->call('save')->assertNotified('Alguien ha cambiado un texto legal mientras tanto');

        $this->assertSame('<p>Aviso de otra persona</p>', $this->settings()->getStored('legal_notice_content'));
    }

    public function test_it_is_refused_when_somebody_changed_that_page_meanwhile(): void
    {
        $this->settings()->set('legal_terms_content', self::OWN);
        $page = Livewire::test(LegalPagesSettings::class);
        $this->settings()->set('legal_terms_content', '<p>De otra persona</p>');

        $page->callAction($this->action('apply'), ['confirmation' => true])
            ->assertNotified('Alguien ha cambiado un texto legal mientras tanto');
        $page->callAction($this->action('keep'))
            ->assertNotified('Alguien ha cambiado un texto legal mientras tanto');

        $this->assertSame('<p>De otra persona</p>', $this->settings()->getStored('legal_terms_content'));
        $this->assertFalse($this->templates()->status(self::PAGE)?->kept);
    }

    public function test_keeping_the_own_text_silences_the_notice_and_can_still_be_compared_and_applied(): void
    {
        $this->settings()->set('legal_terms_content', self::OWN);
        $this->assertSame('1', LegalPagesSettings::getNavigationBadge());

        Livewire::test(LegalPagesSettings::class)
            ->callAction($this->action('keep'))
            ->assertNotified('Te quedas con tu texto')
            ->assertDispatched('refresh-sidebar')
            ->assertSee('Elegiste quedarte con tu texto')
            ->assertActionDoesNotExist($this->action('keep'))
            ->assertActionVisible($this->action('compare'))
            ->assertActionVisible($this->action('apply'));

        $this->assertNull(LegalPagesSettings::getNavigationBadge());
        $this->assertSame(self::OWN, $this->settings()->getStored('legal_terms_content'));
    }

    public function test_nothing_is_applied_nor_kept_while_impersonating(): void
    {
        $this->settings()->set('legal_terms_content', self::OWN);
        $context = Mockery::mock(ImpersonationContextInterface::class);
        $context->shouldReceive('isActive')->andReturn(true);
        $context->shouldReceive('mode')->andReturn(ImpersonationMode::Simulate);
        $context->shouldIgnoreMissing();
        $this->app->instance(ImpersonationContextInterface::class, $context);

        $page = Livewire::test(LegalPagesSettings::class);
        $page->callAction($this->action('apply'), ['confirmation' => true])->assertNotified('No se guarda mientras impersonas');
        $page->callAction($this->action('keep'))->assertNotified('No se guarda mientras impersonas');

        $this->assertSame(self::OWN, $this->settings()->getStored('legal_terms_content'));
        $this->assertFalse($this->templates()->status(self::PAGE)?->kept);
    }

    public function test_the_permission_is_asked_again_when_the_action_runs(): void
    {
        $this->settings()->set('legal_terms_content', self::OWN);
        $page = Livewire::test(LegalPagesSettings::class)->mountAction($this->action('apply'))->fillForm(['confirmation' => true]);
        $this->actingAs(UserModel::factory()->create());

        $page->callMountedAction()->assertForbidden();

        $this->assertSame(self::OWN, $this->settings()->getStored('legal_terms_content'));
    }

    public function test_a_page_opened_before_the_site_was_updated_is_refused_as_any_other_old_one(): void
    {
        $this->settings()->set('legal_terms_content', self::OWN);
        $page = Livewire::test(LegalPagesSettings::class)->fillForm(['legal_terms_content' => '<p>Lo que estaba escribiendo</p>']);

        // As the version before this one left it in the browser: one text for the three pages, and nothing of templates
        /** @var array{data: array<string, mixed>, checksum?: string} $snapshot */
        $snapshot = $page->__get('snapshot');
        unset($snapshot['checksum'], $snapshot['data']['loadedTexts'], $snapshot['data']['seenTemplates'], $snapshot['data']['offeredTemplates']);
        $snapshot['data']['loadedTextsState'] = hash('sha256', 'lo que hubiera');
        $snapshot['checksum'] = Checksum::generate($snapshot);

        app(HandleComponents::class)->update($snapshot, [], [['path' => '', 'method' => 'save', 'params' => []]]);

        Notification::assertNotified('Alguien ha cambiado un texto legal mientras tanto');
        $this->assertSame(self::OWN, $this->settings()->getStored('legal_terms_content'));
    }

    public function test_the_same_words_with_another_image_can_be_compared_and_replaced(): void
    {
        $this->settings()->set('legal_terms_content', $this->templates()->content(self::PAGE).'<p><img src="https://example.org/a.png" alt=""></p>');

        Livewire::test(LegalPagesSettings::class)
            ->assertSee('con cambios hechos a mano')
            ->assertActionVisible($this->action('apply'))
            ->mountAction($this->action('compare'))
            ->assertMountedActionModalSee('Las palabras son las mismas, pero cambian enlaces, imágenes o formato.');

        $this->assertNull(LegalPagesSettings::getNavigationBadge());
    }

    public function test_a_page_saved_with_nothing_in_it_can_start_from_the_template(): void
    {
        $this->settings()->set('legal_terms_content', '');

        $page = Livewire::test(LegalPagesSettings::class)
            ->assertSee('Esta página no tiene texto guardado. Puedes empezar con la plantilla de la web.')
            ->assertActionDoesNotExist($this->action('compare'))
            ->assertActionDoesNotExist($this->action('keep'))
            ->mountAction($this->action('apply'))
            ->assertMountedActionModalSee('Entiendo que la plantilla se guarda como texto de esta página')
            ->assertMountedActionModalDontSee('El texto de antes');
        $this->assertNull(LegalPagesSettings::getNavigationBadge());

        $page->unmountAction()
            ->callAction($this->action('apply'), ['confirmation' => true])
            ->assertNotified('Plantilla aplicada');

        $this->assertSame($this->templates()->content(self::PAGE), $this->settings()->getStored('legal_terms_content'));
    }

    public function test_what_somebody_saves_right_after_applying_is_not_taken_as_seen(): void
    {
        $this->settings()->set('legal_terms_content', self::OWN);
        $real = $this->templates();
        $settings = $this->settings();
        $racing = Mockery::mock(LegalTemplatesInterface::class);
        $racing->shouldReceive('apply')->andReturnUsing(static function (mixed ...$arguments) use ($real, $settings): LegalTemplateApplicationDTO {
            $result = $real->apply(...$arguments);
            // Between the commit and what the page does next
            $settings->set('legal_terms_published', '1');

            return $result;
        });
        $racing->shouldReceive('pages')->andReturn($real->pages());
        $racing->shouldReceive('status')->andReturnUsing($real->status(...));
        $racing->shouldReceive('content')->andReturnUsing($real->content(...));
        $racing->shouldReceive('notices')->andReturnUsing($real->notices(...));
        $racing->shouldReceive('noteSaved')->andReturnUsing($real->noteSaved(...));
        $this->app->instance(LegalTemplatesInterface::class, $racing);

        Livewire::test(LegalPagesSettings::class)
            ->callAction($this->action('apply'), ['confirmation' => true])
            ->assertNotified('Plantilla aplicada')
            ->call('save')
            ->assertNotified('Alguien ha cambiado un texto legal mientras tanto');

        $this->assertSame('1', $this->settings()->getStored('legal_terms_published'));
    }

    public function test_saving_notes_which_template_the_text_comes_from(): void
    {
        $current = (string) LegalTemplateCatalog::version(self::PAGE);

        // A site with nothing saved keeps the texts the editor offers, one of them changed by hand
        $page = $this->saving(['legal_terms_content' => $this->templates()->content(self::PAGE).'<p>Un añadido</p>']);
        $this->assertSame($current, $this->settings()->getStored('legal_terms_template_version'));
        $this->assertSame(LegalTemplateState::CurrentEdited, $this->templates()->status(self::PAGE)?->state);
        $this->assertSame(LegalTemplateState::Current, $this->templates()->status('aviso-legal')?->state);

        // Emptied and written again from nothing, in the same page: it no longer comes from any
        $page->fillForm(['legal_terms_content' => ''])->call('save')->assertHasNoFormErrors();
        $page->fillForm(['legal_terms_content' => self::OWN])->call('save')->assertHasNoFormErrors();
        $this->assertSame(LegalTemplateState::Unknown, $this->templates()->status(self::PAGE)?->state);
    }

    public function test_a_restored_text_is_not_said_to_come_from_the_template_it_replaces(): void
    {
        $this->settings()->set('legal_terms_content', self::OWN);
        Livewire::test(LegalPagesSettings::class)->callAction($this->action('apply'), ['confirmation' => true]);
        $old = LegalPageVersionModel::query()->where('content', self::OWN)->sole();

        Livewire::withQueryParams([LegalPagesSettings::RESTORE_QUERY => LegalPagesSettings::stageRestoration($old->id)])
            ->test(LegalPagesSettings::class)
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(self::OWN, $this->settings()->getStored('legal_terms_content'));
        $status = $this->templates()->status(self::PAGE);
        $this->assertSame(LegalTemplateState::Unknown, $status?->state);
        $this->assertTrue($status->hasNotice());
    }

    public function test_the_menu_counts_only_for_who_may_change_the_pages_and_never_breaks_the_panel(): void
    {
        $this->settings()->set('legal_terms_content', self::OWN);
        $this->settings()->set('legal_notice_content', '<p>Nuestro aviso</p>');
        $this->assertSame('2', LegalPagesSettings::getNavigationBadge());

        $this->actingAs(UserModel::factory()->create());
        $this->assertNull(LegalPagesSettings::getNavigationBadge());

        $this->actingAs($this->admin);
        $this->app->bind(LegalTemplatesInterface::class, static fn (): never => throw new RuntimeException('The settings cannot be read'));
        $this->assertNull(LegalPagesSettings::getNavigationBadge());
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return Testable<LegalPagesSettings>
     */
    private function saving(array $fields): Testable
    {
        return Livewire::test(LegalPagesSettings::class)->fillForm($fields)->call('save')->assertHasNoFormErrors();
    }

    private function action(string $name, string $page = self::PAGE): TestAction
    {
        return TestAction::make(LegalPagesSettings::templateActionName($name, $page))->schemaComponent(LegalPagesSettings::templateSectionKey($page));
    }

    private function settings(): SettingsServiceInterface
    {
        return $this->app->make(SettingsServiceInterface::class);
    }

    private function templates(): LegalTemplatesInterface
    {
        return $this->app->make(LegalTemplatesInterface::class);
    }
}
