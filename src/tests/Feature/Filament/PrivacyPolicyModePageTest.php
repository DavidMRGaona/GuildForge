<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Legal\DTOs\PolicyAssemblyDTO;
use App\Application\Legal\DTOs\PolicyGapDTO;
use App\Application\Legal\Services\LegalTextRendererInterface;
use App\Application\Legal\Services\LegalTextStoreInterface;
use App\Application\Legal\Services\PolicyAssemblyRunnerInterface;
use App\Application\Services\LegalPageServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Domain\Legal\Enums\PolicyGapReason;
use App\Domain\Legal\Enums\PrivacyPolicyMode;
use App\Filament\Pages\Settings\LegalPageHistory;
use App\Filament\Pages\Settings\LegalPagesSettings;
use App\Filament\Support\LegalLabels\UnknownLegalLabels;
use App\Infrastructure\Legal\PrivacyPolicyKeys;
use App\Infrastructure\Persistence\Eloquent\Models\LegalPageVersionModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Legal\InProcessPolicyAssemblyRunner;
use Tests\TestCase;

/**
 * The privacy tab of the legal pages in its two modes (core#1286).
 */
final class PrivacyPolicyModePageTest extends TestCase
{
    use LazilyRefreshDatabase;

    private UserModel $admin;

    /** What the process answers the next time it is asked */
    private ?PolicyAssemblyDTO $answer = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = UserModel::factory()->admin()->create();
        $this->actingAs($this->admin);
        $this->answer = $this->assembly();
        $this->app->instance(PolicyAssemblyRunnerInterface::class, new InProcessPolicyAssemblyRunner($this->answer(...)));
    }

    private function answer(): ?PolicyAssemblyDTO
    {
        return $this->answer;
    }

    /**
     * @param  list<PolicyGapDTO>  $gaps
     */
    private function assembly(string $html = '<h2>1. Montada</h2><p>Primera versión</p>', array $gaps = [], bool $modulesRead = true): PolicyAssemblyDTO
    {
        return new PolicyAssemblyDTO($html, $gaps, [], [], $modulesRead);
    }

    private function settings(): SettingsServiceInterface
    {
        return $this->app->make(SettingsServiceInterface::class);
    }

    /**
     * @param  array<string, string>  $values
     */
    private function store(array $values): void
    {
        foreach ($values as $key => $value) {
            $this->settings()->set($key, $value);
        }
    }

    private function mode(): PrivacyPolicyMode
    {
        return $this->app->make(LegalTextStoreInterface::class)->privacyPolicy()->mode;
    }

    private function shown(): ?string
    {
        return $this->app->make(LegalPageServiceInterface::class)->getPublishedPage(PrivacyPolicyKeys::SLUG)?->content;
    }

    private function action(string $name): TestAction
    {
        return TestAction::make($name)->schemaComponent(LegalPagesSettings::ASSEMBLED_POLICY_KEY);
    }

    /**
     * @return Testable<LegalPagesSettings>
     */
    private function page(): Testable
    {
        return Livewire::test(LegalPagesSettings::class);
    }

    public function test_a_site_with_a_text_opens_on_its_own_text_with_no_notice_of_any_template(): void
    {
        $this->store([PrivacyPolicyKeys::OWN_TEXT => '<p>Mi política</p>', PrivacyPolicyKeys::PUBLISHED => '1']);

        $this->page()
            ->assertSet('data.'.PrivacyPolicyKeys::MODE, 'own')
            ->assertFormFieldVisible(PrivacyPolicyKeys::OWN_TEXT)
            ->assertFormFieldHidden(PrivacyPolicyKeys::ADDENDUM)
            ->assertDontSee('plantilla')
            ->assertDontSee('assemblePolicy');

        // Saving something else leaves the policy to the letter
        $this->page()->fillForm(['legal_entity_phone' => '600000000'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('<p>Mi política</p>', $this->shown());
        $this->assertSame('<p>Mi política</p>', $this->settings()->getStored(PrivacyPolicyKeys::OWN_TEXT));
    }

    public function test_a_site_without_a_text_opens_on_the_assembled_one_and_can_save_the_rest_of_the_page(): void
    {
        $this->page()
            ->assertSet('data.'.PrivacyPolicyKeys::MODE, 'assembled')
            ->assertFormFieldVisible(PrivacyPolicyKeys::ADDENDUM)
            ->assertFormFieldHidden(PrivacyPolicyKeys::OWN_TEXT)
            ->assertSee('Todavía no se ha aplicado ninguna.')
            ->fillForm(['legal_entity_name' => 'Asociación Dados', PrivacyPolicyKeys::ADDENDUM => '<p>Apartado</p>'])
            ->call('save')
            ->assertHasNoFormErrors();

        $policy = $this->app->make(LegalTextStoreInterface::class)->privacyPolicy();
        $this->assertFalse($policy->chosen, 'Nobody chose yet');
        $this->assertSame('<p>Apartado</p>', $policy->addendum);
        $this->assertNull($this->shown());
        $this->assertSame(0, LegalPageVersionModel::query()->where('page', PrivacyPolicyKeys::SLUG)->count());
    }

    public function test_the_assembled_mode_cannot_be_saved_before_there_is_something_applied_to_show(): void
    {
        $this->store([PrivacyPolicyKeys::OWN_TEXT => '<p>Mi política</p>', PrivacyPolicyKeys::PUBLISHED => '1']);

        $this->page()->fillForm([PrivacyPolicyKeys::MODE => 'assembled'])->call('save')->assertHasFormErrors([PrivacyPolicyKeys::MODE]);
        $this->assertSame('<p>Mi política</p>', $this->shown());

        // Nor can a site without any text publish the page
        $this->store([PrivacyPolicyKeys::OWN_TEXT => '', PrivacyPolicyKeys::PUBLISHED => '']);
        $this->page()->fillForm([PrivacyPolicyKeys::PUBLISHED => true])->call('save')->assertHasFormErrors([PrivacyPolicyKeys::MODE]);
    }

    public function test_applying_the_assembled_policy_keeps_the_own_text_and_going_back_brings_it(): void
    {
        $this->store([PrivacyPolicyKeys::OWN_TEXT => '<p>Mi política</p>', PrivacyPolicyKeys::PUBLISHED => '1', PrivacyPolicyKeys::ADDENDUM => '<p>Apartado</p>']);

        $page = $this->page()
            ->fillForm([PrivacyPolicyKeys::MODE => 'assembled', 'legal_entity_phone' => '600000000'])
            ->call('assemblePolicy')
            ->assertSee('Primera versión')
            ->callAction($this->action('applyAssembledPolicy'))
            ->assertHasNoFormErrors()
            ->assertNotified('Política montada aplicada');

        $this->assertSame(PrivacyPolicyMode::Assembled, $this->mode());
        $this->assertStringContainsString('Primera versión', (string) $this->shown());
        $this->assertStringEndsWith('<p>Apartado</p>', (string) $this->shown());
        $this->assertNotSame('600000000', $this->settings()->getStored('legal_entity_phone'), 'What was not saved is still not saved');
        $this->assertSame([['before_history', 'own', null], ['applied', 'assembled', (string) $this->admin->id]], $this->versions());

        // The same page goes on: saving the rest, and back to the own text
        $page->call('save')->assertHasNoFormErrors()->assertNotified('Páginas legales guardadas correctamente');
        $this->assertSame('600000000', $this->settings()->getStored('legal_entity_phone'));
        $this->page()->fillForm([PrivacyPolicyKeys::MODE => 'own'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('<p>Mi política</p>', $this->shown());
        $this->assertSame(['saved', 'own', (string) $this->admin->id], $this->versions()[2]);

        // And to the assembled one again, which was kept too: no need to apply it another time
        $this->page()->fillForm([PrivacyPolicyKeys::MODE => 'assembled'])->call('save')->assertHasNoFormErrors();
        $this->assertStringContainsString('Primera versión', (string) $this->shown());
    }

    /**
     * @return list<array{string, string, ?string}> reason, kind and account, oldest first
     */
    private function versions(): array
    {
        return array_values(LegalPageVersionModel::query()->where('page', PrivacyPolicyKeys::SLUG)->orderBy('created_at')->orderBy('id')->get()
            ->map(static fn (LegalPageVersionModel $row): array => [$row->reason, $row->kind, $row->changed_by])->all());
    }

    public function test_the_page_never_changes_by_itself_and_the_panel_tells_what_would(): void
    {
        $this->store([PrivacyPolicyKeys::MODE => 'assembled', PrivacyPolicyKeys::APPLIED_TEXT => '<h2>1. Montada</h2><p>Primera versión</p>', PrivacyPolicyKeys::PUBLISHED => '1']);

        $this->page()->call('assemblePolicy')
            ->assertSee('Lo aplicado es lo mismo que saldría ahora.')
            ->assertDontSeeHtml('applyAssembledPolicy');

        $this->answer = $this->assembly('<h2>1. Montada</h2><p>Segunda versión</p>');
        $this->page()->call('assemblePolicy')
            ->assertSeeHtml('(añadido: </span>Segunda')
            ->assertSeeHtml('applyAssembledPolicy');
        $this->assertStringContainsString('Primera versión', (string) $this->shown());
    }

    public function test_a_policy_that_cannot_be_put_together_is_a_notice_and_nothing_else(): void
    {
        $this->answer = null;

        $this->page()->call('assemblePolicy')
            ->assertOk()
            ->assertSee('No se ha podido montar la política.')
            ->assertDontSeeHtml('applyAssembledPolicy')
            ->assertActionVisible($this->action('assembleAgain'));
    }

    public function test_what_is_missing_is_named_and_has_to_be_ticked(): void
    {
        $this->answer = $this->assembly(gaps: [new PolicyGapDTO('dice-tower', PolicyGapReason::Unreadable, false), new PolicyGapDTO('forum', PolicyGapReason::NotLoaded, true)]);

        $page = $this->page()->call('assemblePolicy')
            ->assertSee(['dice-tower', 'No se puede leer lo que dice este módulo. La política no dice nada de él.', 'forum', 'En su lugar va un texto general de la web sobre ese módulo.'])
            ->callAction($this->action('applyAssembledPolicy'), ['confirmation' => false])
            ->assertHasActionErrors(['confirmation']);
        $this->assertNull($this->settings()->getStored(PrivacyPolicyKeys::APPLIED_TEXT));

        $page->setActionData(['confirmation' => true])->callMountedAction()->assertHasNoActionErrors();
        $this->assertNotNull($this->settings()->getStored(PrivacyPolicyKeys::APPLIED_TEXT));
    }

    public function test_with_the_modules_unread_there_is_nothing_to_apply(): void
    {
        $this->answer = $this->assembly(modulesRead: false);

        $this->page()->call('assemblePolicy')
            ->assertSee('No se ha podido leer qué módulos tiene el sitio')
            ->assertDontSeeHtml('applyAssembledPolicy');
    }

    public function test_a_policy_that_changed_since_it_was_shown_is_shown_again_before_applying_it(): void
    {
        $page = $this->page()->call('assemblePolicy');
        $this->answer = $this->assembly('<p>Otra política</p>');

        $page->callAction($this->action('applyAssembledPolicy'))
            ->assertNotified('No se ha aplicado nada')
            ->assertSee('Otra política');
        $this->assertNull($this->settings()->getStored(PrivacyPolicyKeys::APPLIED_TEXT));

        $page->callAction($this->action('applyAssembledPolicy'));
        $this->assertSame('<p>Otra política</p>', $this->settings()->getStored(PrivacyPolicyKeys::APPLIED_TEXT));
    }

    public function test_copying_to_the_own_text_only_fills_the_editor(): void
    {
        $this->store([PrivacyPolicyKeys::MODE => 'assembled', PrivacyPolicyKeys::APPLIED_TEXT => '<p>Montada {{plazo_baja}}</p>', PrivacyPolicyKeys::ADDENDUM => '<p>Apartado</p>', PrivacyPolicyKeys::PUBLISHED => '1']);
        $before = $this->shown();

        $page = $this->page()->callAction($this->action('copyToOwnText'))->assertHasNoActionErrors()->assertSet('data.'.PrivacyPolicyKeys::MODE, 'own');
        $this->assertSame($before, $this->shown());

        $page->call('save')->assertHasNoFormErrors();
        $this->assertSame(PrivacyPolicyMode::Own, $this->mode());
        $this->assertSame('<p>Montada {{plazo_baja}}</p><p>Apartado</p>', $this->settings()->getStored(PrivacyPolicyKeys::OWN_TEXT));
        $this->assertSame('<p>Montada {{plazo_baja}}</p>', $this->settings()->getStored(PrivacyPolicyKeys::APPLIED_TEXT), 'The assembled one is kept');
    }

    public function test_copying_over_a_written_text_needs_the_box(): void
    {
        $this->store([PrivacyPolicyKeys::MODE => 'assembled', PrivacyPolicyKeys::APPLIED_TEXT => '<p>Montada</p>', PrivacyPolicyKeys::OWN_TEXT => '<p>Mi política</p>']);

        $page = $this->page()->callAction($this->action('copyToOwnText'), ['confirmation' => false])->assertHasActionErrors(['confirmation']);
        $page->setActionData(['confirmation' => true])->callMountedAction()->assertHasNoActionErrors()->call('save');

        $this->assertSame('<p>Montada</p>', $this->settings()->getStored(PrivacyPolicyKeys::OWN_TEXT));
    }

    public function test_what_was_typed_in_the_text_out_of_sight_is_saved_too(): void
    {
        $this->store([PrivacyPolicyKeys::MODE => 'assembled', PrivacyPolicyKeys::APPLIED_TEXT => '<p>Montada</p>', PrivacyPolicyKeys::OWN_TEXT => '<p>Mi política</p>']);

        $this->page()
            ->set('data.'.PrivacyPolicyKeys::MODE, 'own')
            ->set('data.'.PrivacyPolicyKeys::OWN_TEXT, '<p>Mi política, retocada</p>')
            ->set('data.'.PrivacyPolicyKeys::MODE, 'assembled')
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('<p>Mi política, retocada</p>', $this->settings()->getStored(PrivacyPolicyKeys::OWN_TEXT));
        $this->assertSame(PrivacyPolicyMode::Assembled, $this->mode());
    }

    public function test_an_older_page_never_undoes_what_was_applied_meanwhile(): void
    {
        $this->store([PrivacyPolicyKeys::OWN_TEXT => '<p>Mi política</p>']);
        $older = $this->page();
        $this->page()->fillForm([PrivacyPolicyKeys::MODE => 'assembled'])->call('assemblePolicy')->callAction($this->action('applyAssembledPolicy'));

        $older->fillForm(['legal_entity_phone' => '600000000'])->call('save')->assertNotified('Alguien ha cambiado un texto legal mientras tanto');
        $this->assertSame(PrivacyPolicyMode::Assembled, $this->mode());
    }

    public function test_applying_does_not_hide_a_change_somebody_made_to_another_page(): void
    {
        $page = $this->page()->call('assemblePolicy');
        $this->store(['legal_notice_content' => '<p>De otra persona</p>']);

        $page->callAction($this->action('applyAssembledPolicy'))->assertNotified('Política montada aplicada')
            ->fillForm(['legal_notice_content' => '<p>Mío</p>'])->call('save')
            ->assertNotified('Alguien ha cambiado un texto legal mientras tanto');
        $this->assertSame('<p>De otra persona</p>', $this->settings()->getStored('legal_notice_content'));
    }

    public function test_the_browser_cannot_put_in_the_form_a_mode_or_an_applied_text_of_its_own(): void
    {
        $this->store([PrivacyPolicyKeys::OWN_TEXT => '<p>Mi política</p>']);

        $this->page()->set('data.'.PrivacyPolicyKeys::MODE, 'someday')->call('save')->assertHasFormErrors([PrivacyPolicyKeys::MODE]);
        $this->page()->set('data.'.PrivacyPolicyKeys::APPLIED_TEXT, '<p>Inventada</p>')->call('save');

        $this->assertNull($this->settings()->getStored(PrivacyPolicyKeys::APPLIED_TEXT));
        $this->assertSame(PrivacyPolicyMode::Own, $this->mode());
    }

    public function test_nothing_is_applied_while_impersonating(): void
    {
        $page = $this->page()->call('assemblePolicy');
        $context = Mockery::mock(ImpersonationContextInterface::class);
        $context->shouldReceive('isActive')->andReturn(true);
        $context->shouldReceive('mode')->andReturn(ImpersonationMode::Simulate);
        $this->app->instance(ImpersonationContextInterface::class, $context);

        $page->callAction($this->action('applyAssembledPolicy'))->assertNotified('No se guarda mientras impersonas');
        $this->assertNull($this->settings()->getStored(PrivacyPolicyKeys::APPLIED_TEXT));
    }

    public function test_only_who_manages_the_pages_puts_the_policy_together(): void
    {
        $page = $this->page();
        $this->actingAs(UserModel::factory()->create());

        $page->call('assemblePolicy')->assertForbidden();
    }

    public function test_a_version_of_an_assembled_policy_comes_back_as_own_text_and_the_history_says_so(): void
    {
        $this->store([PrivacyPolicyKeys::PUBLISHED => '']);
        $this->page()->call('assemblePolicy')->callAction($this->action('applyAssembledPolicy'));
        $version = LegalPageVersionModel::query()->where('kind', 'assembled')->sole();

        Livewire::test(LegalPageHistory::class)
            ->assertSee(['Política montada aplicada', 'Política montada'])
            ->mountAction(TestAction::make('restoreVersion')->table($version))
            ->assertMountedActionModalSee('la política pasa a "Texto propio"');

        Livewire::withQueryParams([LegalPagesSettings::RESTORE_QUERY => LegalPagesSettings::stageRestoration($version->id)])
            ->test(LegalPagesSettings::class)
            ->assertSet('data.'.PrivacyPolicyKeys::MODE, 'own')
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(PrivacyPolicyMode::Own, $this->mode());
        $this->assertStringContainsString('Primera versión', (string) $this->settings()->getStored(PrivacyPolicyKeys::OWN_TEXT));
        $this->assertNotNull($this->settings()->getStored(PrivacyPolicyKeys::APPLIED_TEXT));
    }

    public function test_a_label_nobody_fills_in_is_told_under_its_editor_and_on_saving(): void
    {
        $this->store([PrivacyPolicyKeys::OWN_TEXT => '<p>{{plazo_baja}} y {{plazo_inventado}}</p>']);

        $this->page()
            ->assertSee(['Hay etiquetas que no existen', '{{plazo_inventado}}'])
            ->fillForm(['legal_entity_phone' => '600000000'])
            ->call('save')
            ->assertNotified('Hay etiquetas que no existen');
    }

    /**
     * @return array<string, array{mixed, list<string>}>
     */
    public static function labels(): array
    {
        return [
            'the ones there are' => ['<p>{{nombre}} {{ Plazo_Baja }} {{estadisticas_herramienta}} {{tabla_cookies}}</p>', []],
            'a name nobody knows, once' => ['<p>{{plazo_x}}</p><p>{{plazo_x}} {{otra}}</p>', ['{{plazo_x}}', '{{otra}}']],
            'the data of the association take no spaces nor capitals' => ['<p>{{ nombre }} {{Email}}</p>', ['{{ nombre }}', '{{Email}}']],
            'a name split by a format' => ['<p>{{plazo_<strong>baja</strong>}}</p>', ['{{plazo_baja}}']],
            'the document of an editor' => [['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'a {{nada}}']]]]], ['{{nada}}']],
            'nothing' => [null, []],
        ];
    }

    /**
     * @param  list<string>  $expected
     */
    #[DataProvider('labels')]
    public function test_the_labels_nothing_fills_in_are_the_ones_the_page_leaves_as_written(mixed $text, array $expected): void
    {
        $this->assertSame($expected, (new UnknownLegalLabels)->in($text));

        if (is_string($text)) {
            $page = html_entity_decode(strip_tags($this->app->make(LegalTextRendererInterface::class)->render($text)));
            preg_match_all('/\{\{[^{}]*\}\}/', $page, $left);
            $this->assertSame($expected, array_values(array_unique($left[0])));
        }
    }
}
