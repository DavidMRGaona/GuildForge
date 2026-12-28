<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Legal\DTOs\PolicyAssemblyDTO;
use App\Application\Legal\DTOs\PolicyGapDTO;
use App\Application\Legal\DTOs\PolicyModuleTextDTO;
use App\Application\Legal\DTOs\UsageMeasurementDTO;
use App\Application\Legal\Services\AppliedPolicyReviewInterface;
use App\Application\Legal\Services\AssembledPolicyInterface;
use App\Application\Legal\Services\LegalTextStoreInterface;
use App\Application\Legal\Services\PolicyAssemblyRunnerInterface;
use App\Application\Services\LegalPageServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Legal\Enums\PolicyGapReason;
use App\Domain\Legal\Enums\PolicyTextOrigin;
use App\Filament\Livewire\AssembledPolicyPreview;
use App\Filament\Pages\Settings\LegalPagesSettings;
use App\Infrastructure\Legal\PrivacyPolicyKeys;
use App\Infrastructure\Persistence\Eloquent\Models\ModuleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Mockery;
use RuntimeException;
use Tests\Support\Legal\InProcessPolicyAssemblyRunner;
use Tests\TestCase;

/**
 * The panel telling that the applied privacy policy no longer fits the site (core#1287).
 */
final class AppliedPolicyReviewPageTest extends TestCase
{
    use LazilyRefreshDatabase;

    private InProcessPolicyAssemblyRunner $runner;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->actingAs(UserModel::factory()->admin()->create());
        $this->settings()->set(PrivacyPolicyKeys::PUBLISHED, '1');
        $this->now($this->policy());
        $state = $this->app->make(LegalTextStoreInterface::class)->privacyPolicy()->fingerprint();
        $this->app->make(AssembledPolicyInterface::class)->apply($this->policy()->fingerprint(), $state, true, null);
    }

    private function settings(): SettingsServiceInterface
    {
        return $this->app->make(SettingsServiceInterface::class);
    }

    private function review(): AppliedPolicyReviewInterface
    {
        return $this->app->make(AppliedPolicyReviewInterface::class);
    }

    /**
     * @param  array<string, string>  $modules
     * @param  list<PolicyGapDTO>  $gaps
     */
    private function policy(array $modules = ['forum' => 'Foro'], array $gaps = [], UsageMeasurementDTO $usage = new UsageMeasurementDTO, PolicyTextOrigin $origin = PolicyTextOrigin::Own): PolicyAssemblyDTO
    {
        $texts = [];

        foreach ($modules as $module => $text) {
            $texts[] = new PolicyModuleTextDTO($module, $origin, '2.0.0', hash('sha256', $text));
        }

        return new PolicyAssemblyDTO('<p>Política</p><p>'.implode('</p><p>', $modules).'</p>'.($usage->measured ? '<p>Medimos</p>' : ''), $gaps, [], [], moduleTexts: $texts, coreTexts: ['base' => 'a'], usage: $usage);
    }

    private function now(?PolicyAssemblyDTO $assembly): void
    {
        $this->app->instance(PolicyAssemblyRunnerInterface::class, $this->runner = new InProcessPolicyAssemblyRunner(static fn (): ?PolicyAssemblyDTO => $assembly));
        Cache::forget('legal_policy_assembly:last');
    }

    private function keepAction(): TestAction
    {
        return TestAction::make('keepAppliedPolicy')->schemaComponent(LegalPagesSettings::ASSEMBLED_POLICY_KEY);
    }

    public function test_a_policy_that_fits_has_no_number_nor_anything_to_keep(): void
    {
        $this->assertNull(LegalPagesSettings::getNavigationBadge());

        Livewire::test(LegalPagesSettings::class)
            ->assertDontSee('Política sin revisar')
            ->assertActionDoesNotExist($this->keepAction());
    }

    public function test_the_menu_counts_it_with_the_templates_and_puts_nothing_together(): void
    {
        $this->now($this->policy(['forum' => 'Foro', 'surveys' => 'Encuestas']));
        $this->review()->check();
        $this->now(null);

        $this->assertSame('1', LegalPagesSettings::getNavigationBadge());

        $this->settings()->set('legal_terms_content', '<p>Nuestros términos</p>');
        $this->assertSame('2', LegalPagesSettings::getNavigationBadge());
        $this->assertSame(0, $this->runner->runs);
    }

    public function test_the_panel_says_what_changed_by_the_name_of_each_module_while_it_is_put_together(): void
    {
        ModuleModel::factory()->create(['name' => 'surveys', 'display_name' => 'Encuestas']);
        $this->now($this->policy(['surveys' => 'Encuestas'], usage: new UsageMeasurementDTO(measured: true)));
        $this->review()->check();

        Livewire::test(AssembledPolicyPreview::class)
            ->assertSee('La política aplicada ya no encaja con lo que hace el sitio')
            ->assertSeeInOrder(['forum.', 'todavía habla de este módulo', 'Encuestas.', 'no dice nada de este módulo', 'Estadísticas de uso.', 'la política aplicada no lo dice'])
            ->assertSee('La página no cambia sola');
    }

    public function test_opening_the_panel_notes_what_it_finds(): void
    {
        $this->now($this->policy(['forum' => 'Otra cosa']));

        Livewire::test(AssembledPolicyPreview::class)
            ->call('assemble')
            ->assertSee('Ahora dice otra cosa')
            ->assertDispatched('refresh-sidebar');

        $this->assertSame('1', LegalPagesSettings::getNavigationBadge());
        $this->assertStringContainsString('Foro', (string) $this->app->make(LegalPageServiceInterface::class)->getPublishedPage(PrivacyPolicyKeys::SLUG)?->content, 'The page stays as it was');
    }

    public function test_keeping_the_applied_one_says_what_the_policy_leaves_out_and_takes_the_number_away(): void
    {
        $this->now($this->policy(['forum' => 'Foro', 'surveys' => 'Encuestas']));
        $this->review()->check();

        Livewire::test(LegalPagesSettings::class)
            ->assertSee('Política sin revisar')
            ->mountAction($this->keepAction())
            ->assertMountedActionModalSee(['surveys.', 'no dice nada de este módulo', 'la política lo estará callando'])
            ->callMountedAction()
            ->assertNotified('Mantienes la política actual')
            ->assertDispatched('refresh-sidebar')
            ->assertDontSee('Política sin revisar');

        $this->assertNull(LegalPagesSettings::getNavigationBadge());
        Livewire::test(AssembledPolicyPreview::class)->assertSee('La política actual se mantiene desde el')->assertSee('surveys.');
    }

    public function test_what_changed_with_the_dialog_open_is_not_kept(): void
    {
        $this->now($this->policy(['forum' => 'Foro', 'surveys' => 'Encuestas']));
        $this->review()->check();
        $page = Livewire::test(LegalPagesSettings::class)->mountAction($this->keepAction());
        $this->now($this->policy(['contacts' => 'Contactos', 'forum' => 'Foro', 'surveys' => 'Encuestas']));
        $this->review()->check();

        $page->callMountedAction()->assertNotified('No se ha cambiado nada');

        $this->assertSame('1', LegalPagesSettings::getNavigationBadge());
    }

    public function test_nothing_is_kept_while_impersonating(): void
    {
        $this->now($this->policy(['forum' => 'Otra cosa']));
        $this->review()->check();
        $page = Livewire::test(LegalPagesSettings::class)->mountAction($this->keepAction());
        $context = Mockery::mock(ImpersonationContextInterface::class);
        $context->shouldReceive('isActive')->andReturnTrue();
        $context->shouldReceive('mode')->andReturnNull();
        $this->app->instance(ImpersonationContextInterface::class, $context);

        $page->callMountedAction()
            ->assertNotified(__('filament.pages.legal.history.impersonating_title'))
            ->assertNotNotified('Mantienes la política actual');

        $this->assertSame('1', LegalPagesSettings::getNavigationBadge());
        $this->assertNull($this->review()->status()->keptAt);
    }

    public function test_a_module_without_text_is_told_even_when_applying_again_would_change_nothing(): void
    {
        $this->now($this->policy(gaps: [new PolicyGapDTO('dice', PolicyGapReason::NoText, false)]));

        Livewire::test(AssembledPolicyPreview::class)
            ->call('assemble')
            ->assertSee('dice.')
            ->assertSee('Explícalo en el apartado de la asociación')
            ->assertSee('aplicar la nueva no lo arregla')
            // Said once, and nothing next to it that sounds as if all were well
            ->assertDontSee('A esta política le falta algo')
            ->assertDontSee('Lo aplicado es lo mismo que saldría ahora');

        // Nothing to apply, so nobody is told to
        Livewire::test(LegalPagesSettings::class)
            ->mountAction($this->keepAction())
            ->assertMountedActionModalSee('Antes de mantenerla, revisa el módulo')
            ->assertMountedActionModalDontSee('Lo recomendable es aplicar la nueva')
            ->callMountedAction();
        Livewire::test(AssembledPolicyPreview::class)
            ->assertSee('La política actual se mantiene desde el')
            ->assertDontSee('puedes aplicar la nueva');
    }

    public function test_a_module_that_only_has_a_gap_but_changes_the_text_can_be_applied_and_that_is_said(): void
    {
        $this->now(self::policy(['forum' => 'Foro', 'surveys' => 'Una copia de otra versión'], [new PolicyGapDTO('surveys', PolicyGapReason::KeptTextOutdated, false, keptTextUsed: true)]));

        Livewire::test(AssembledPolicyPreview::class)
            ->call('assemble')
            ->assertSee('Mira qué cambiaría y decide')
            ->assertDontSee('aplicar la nueva no lo arregla');
        Livewire::test(LegalPagesSettings::class)
            ->mountAction($this->keepAction())
            ->assertMountedActionModalSee('Lo recomendable es aplicar la nueva')
            ->callMountedAction();
        Livewire::test(AssembledPolicyPreview::class)->assertSee('puedes aplicar la nueva');
    }

    public function test_a_result_that_cannot_be_noted_never_costs_the_policy_that_was_put_together(): void
    {
        $review = Mockery::mock(AppliedPolicyReviewInterface::class);
        $review->shouldReceive('applied')->andReturn($this->review()->applied());
        $review->shouldReceive('status')->andReturn($this->review()->status());
        $review->shouldReceive('note')->once()->andThrow(new RuntimeException('no'));
        $this->app->instance(AppliedPolicyReviewInterface::class, $review);
        $log = Log::spy();
        $this->now(self::policy(['forum' => 'Otra cosa']));

        Livewire::test(AssembledPolicyPreview::class)
            ->call('assemble')
            ->assertSet('failed', false)
            ->assertSee('Otra cosa')
            ->assertDispatched(LegalPagesSettings::ASSEMBLED);

        $log->shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context): bool => $context === ['exception' => RuntimeException::class])->once();
    }

    public function test_what_was_already_missing_when_it_was_applied_is_still_said_apart(): void
    {
        $gaps = [new PolicyGapDTO('dice', PolicyGapReason::NoText, false)];
        $this->now(self::policy(gaps: $gaps));
        $state = $this->app->make(LegalTextStoreInterface::class)->privacyPolicy()->fingerprint();
        $this->app->make(AssembledPolicyInterface::class)->apply(self::policy(gaps: $gaps)->fingerprint(), $state, true, null);

        Livewire::test(AssembledPolicyPreview::class)
            ->call('assemble')
            ->assertDontSee('ya no encaja')
            ->assertSee('A esta política le falta algo')
            ->assertSee('Lo aplicado es lo mismo que saldría ahora');
    }

    public function test_without_a_whole_record_it_says_so_and_supposes_nothing(): void
    {
        $this->settings()->set(PrivacyPolicyKeys::APPLIED_RECORD, '');
        $this->now($this->policy(['forum' => 'Otra cosa']));
        $this->review()->check();

        // The paragraphs are only spoken of where they are
        Livewire::test(AssembledPolicyPreview::class)
            ->assertSee('No consta de qué se hizo la política aplicada')
            ->assertDontSee('Ahora dice otra cosa')
            ->assertDontSee('Más abajo tienes los párrafos')
            ->call('assemble')
            ->assertSee('Más abajo tienes los párrafos');
        Livewire::test(LegalPagesSettings::class)
            ->mountAction($this->keepAction())
            ->assertMountedActionModalSee('No consta de qué se hizo')
            ->assertMountedActionModalDontSee('Más abajo tienes los párrafos');
    }

    public function test_it_says_where_the_text_of_each_module_comes_from(): void
    {
        $this->now($this->policy(['forum' => 'Foro'], origin: PolicyTextOrigin::Reserve));

        Livewire::test(AssembledPolicyPreview::class)
            ->call('assemble')
            ->assertSee('De dónde sale el texto de cada módulo')
            ->assertSee('Es un texto general de la web');
    }

    public function test_with_an_own_text_there_is_no_notice(): void
    {
        $this->now($this->policy(['forum' => 'Otra cosa']));
        $this->review()->check();
        $this->settings()->set(PrivacyPolicyKeys::OWN_TEXT, '<p>Mío</p>');
        $this->settings()->set(PrivacyPolicyKeys::MODE, 'own');

        $this->assertNull(LegalPagesSettings::getNavigationBadge());
        Livewire::test(LegalPagesSettings::class)->assertActionDoesNotExist($this->keepAction())->assertDontSee('Política sin revisar');
        Livewire::test(AssembledPolicyPreview::class)->assertDontSee('ya no encaja');
    }
}
