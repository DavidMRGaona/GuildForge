<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Legal\DTOs\PolicyAssemblyDTO;
use App\Application\Legal\DTOs\PolicyGapDTO;
use App\Application\Legal\Services\LegalPageVersionsInterface;
use App\Application\Legal\Services\LegalTextRendererInterface;
use App\Application\Legal\Services\LegalTextStoreInterface;
use App\Application\Legal\Services\PolicyAssemblyRunnerInterface;
use App\Application\Services\LegalPageServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Domain\Legal\Enums\LegalTextKind;
use App\Domain\Legal\Enums\PolicyGapReason;
use App\Domain\Legal\Enums\PrivacyPolicyMode;
use App\Domain\Legal\Exceptions\LegalHistoryNotWritableException;
use App\Domain\Legal\Text\LegalDatumRedaction;
use App\Filament\Impersonation\PanelReadOnlyRule;
use App\Filament\Livewire\AssembledPolicyPreview;
use App\Filament\Pages\Settings\LegalPageHistory;
use App\Filament\Pages\Settings\LegalPagesSettings;
use App\Filament\Support\LegalLabels\UnknownLegalLabels;
use App\Infrastructure\Legal\Policy\AppliedPolicyRecord;
use App\Infrastructure\Legal\PrivacyPolicyKeys;
use App\Infrastructure\Persistence\Eloquent\Models\LegalPageVersionModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Radio;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\NotificationMailbox;
use Filament\Schemas\Components\Component;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Symfony\Component\HttpKernel\Exception\HttpException;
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

    /**
     * The panel of the assembled policy once it has asked, with a new answer.
     *
     * @return Testable<AssembledPolicyPreview>
     */
    private function preview(): Testable
    {
        return Livewire::test(AssembledPolicyPreview::class)->call('assembleAgain');
    }

    /**
     * The page once the panel inside it has told what came out.
     *
     * @param  Testable<LegalPagesSettings>|null  $page
     * @return Testable<LegalPagesSettings>
     */
    private function assembledPage(?Testable $page = null): Testable
    {
        $page ??= $this->page();
        $this->forgetLastAnswer();
        $this->preview();

        return $page->dispatch(LegalPagesSettings::ASSEMBLED, fingerprint: $this->answer?->fingerprint());
    }

    /**
     * @return list<array<string, mixed>> the ones sent since the last time
     */
    private function notices(): array
    {
        $this->app->make(NotificationMailbox::class)->flush();
        $waiting = new Notifications;
        $waiting->mount();
        $waiting->pullNotifications();

        return array_values($waiting->notifications->toArray());
    }

    private function forgetLastAnswer(): void
    {
        Cache::forget('legal_policy_assembly:last');
    }

    public function test_a_site_with_a_text_opens_on_its_own_text_with_no_notice_of_any_template(): void
    {
        $this->store([PrivacyPolicyKeys::OWN_TEXT => '<p>Mi política</p>', PrivacyPolicyKeys::PUBLISHED => '1']);

        $this->page()
            ->assertSet('data.'.PrivacyPolicyKeys::MODE, 'own')
            ->assertDontSee('plantilla');

        // Saving something else leaves the policy to the letter
        $this->page()->fillForm(['legal_entity_phone' => '600000000'])->call('save')->assertHasNoFormErrors()->assertActionNotMounted('goToOwnText');
        $this->assertSame('<p>Mi política</p>', $this->shown());
        $this->assertSame('<p>Mi política</p>', $this->settings()->getStored(PrivacyPolicyKeys::OWN_TEXT));
    }

    public function test_the_browser_changes_the_panel_by_itself_and_both_texts_are_always_in_the_page(): void
    {
        $visibleJs = static fn (string $mode): Closure => static fn (Component $component): bool => $component->getVisibleJs() === "\$get('legal_privacy_mode') === '".$mode."'";

        // Asking the server would wait behind whatever the page is doing
        $this->page()
            ->assertFormFieldExists(PrivacyPolicyKeys::MODE, static fn (Radio $field): bool => ! $field->isLive())
            ->assertFormFieldExists(PrivacyPolicyKeys::OWN_TEXT, $visibleJs('own'))
            ->assertFormFieldExists(PrivacyPolicyKeys::ADDENDUM, $visibleJs('assembled'))
            ->assertSchemaComponentExists(LegalPagesSettings::ASSEMBLED_POLICY_KEY, checkComponentUsing: $visibleJs('assembled'));
    }

    public function test_a_site_without_a_text_opens_on_the_assembled_one_and_can_save_the_rest_of_the_page(): void
    {
        $this->page()
            ->assertSet('data.'.PrivacyPolicyKeys::MODE, 'assembled')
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

    public function test_saving_never_goes_from_the_own_text_to_the_assembled_policy_and_says_so(): void
    {
        $this->store([PrivacyPolicyKeys::OWN_TEXT => '<p>Mi política</p>', PrivacyPolicyKeys::PUBLISHED => '1']);

        $save = function (): void {
            $this->page()
                ->fillForm([PrivacyPolicyKeys::MODE => 'assembled', PrivacyPolicyKeys::ADDENDUM => '<p>Apartado</p>', 'legal_entity_phone' => '600000000'])
                ->call('save')->assertHasNoFormErrors()
                ->assertSet('data.'.PrivacyPolicyKeys::MODE, 'assembled');
            $this->assertSame(['Páginas legales guardadas correctamente', 'Guardado, pero la política sigue siendo el texto propio'], array_column($this->notices(), 'title'));
        };

        $save();
        $this->assertSame('<p>Mi política</p>', $this->shown());
        $this->assertSame(PrivacyPolicyMode::Own, $this->mode());
        $this->assertSame('<p>Apartado</p>', $this->settings()->getStored(PrivacyPolicyKeys::ADDENDUM), 'The rest is saved, the section too');
        $this->assertSame('600000000', $this->settings()->getStored('legal_entity_phone'));

        // Nor with one applied long ago: it would come out by surprise
        $this->store([PrivacyPolicyKeys::MODE => 'own', PrivacyPolicyKeys::APPLIED_TEXT => '<p>Montada antigua</p>']);
        $save();
        $this->assertSame('<p>Mi política</p>', $this->shown());
        $this->assertSame([], $this->versions());
    }

    /**
     * @return array<string, array{array<string, string>, array<string, mixed>, string}>
     */
    public static function emptyPolicies(): array
    {
        return [
            'the own text of a new site' => [[], ['mode' => 'own', 'published' => true], 'Falta el texto propio.'],
            'an own text with nothing but tags' => [[], ['mode' => 'own', 'published' => true, 'content' => '<p></p><h2></h2>'], 'Falta el texto propio.'],
            'going to an own text never written' => [['mode' => 'assembled', 'applied' => '<p>Montada</p>', 'published' => '1'], ['mode' => 'own'], 'Falta el texto propio.'],
            'emptying the published own text' => [['content' => '<p>Mi política</p>', 'published' => '1'], ['content' => '<p></p>'], 'Falta el texto propio.'],
            'only a label with nothing to fill it in' => [['content' => '<p>Mi política</p>', 'published' => '1'], ['content' => '<p>{{telefono}}</p>'], 'Falta el texto propio.'],
            'an assembled policy never applied' => [[], ['published' => true], 'Todavía no has aplicado la política montada'],
        ];
    }

    /**
     * @param  array<string, string>  $stored
     * @param  array<string, mixed>  $form
     */
    #[DataProvider('emptyPolicies')]
    public function test_an_empty_policy_is_never_published_and_the_save_says_what_is_missing(array $stored, array $form, string $missing): void
    {
        $key = static fn (array $values): array => array_combine(array_map(static fn (string $name): string => 'legal_privacy_'.$name, array_keys($values)), $values);
        $this->store([...$key($stored), 'legal_entity_name' => 'Antes']);
        $before = $this->shown();

        $page = $this->page()->fillForm([...$key($form), 'legal_entity_name' => 'Después', 'legal_entity_phone' => ''])->call('save')
            ->assertHasFormErrors([PrivacyPolicyKeys::PUBLISHED])
            ->assertDispatched('form-validation-error')
            ->assertActionNotMounted('goToOwnText');

        $this->assertStringContainsString($missing, $page->errors()->first('data.'.PrivacyPolicyKeys::PUBLISHED));
        $this->assertSame($before, $this->shown());
        $this->assertSame('Antes', $this->settings()->getStored('legal_entity_name'), 'Nothing is saved');
        $this->assertSame([], $this->versions());
    }

    public function test_a_text_made_of_labels_is_looked_at_with_the_data_saved_with_it(): void
    {
        $this->store(['legal_entity_name' => 'Asociación Dados', PrivacyPolicyKeys::MODE => 'own', PrivacyPolicyKeys::OWN_TEXT => '<p>{{nombre}}</p>', PrivacyPolicyKeys::PUBLISHED => '1']);
        $this->assertSame('<p>Asociación Dados</p>', $this->shown());

        // Emptying the datum would leave the page blank
        $this->page()->fillForm(['legal_entity_name' => ''])->call('save')->assertHasFormErrors([PrivacyPolicyKeys::PUBLISHED]);
        $this->assertSame('<p>Asociación Dados</p>', $this->shown());
        $this->assertSame('Asociación Dados', $this->settings()->getStored('legal_entity_name'));
        $this->assertSame([], $this->versions());

        // And filling it in, in the same save that publishes it, is enough
        $this->store(['legal_entity_name' => '', PrivacyPolicyKeys::PUBLISHED => '']);
        $this->page()->fillForm(['legal_entity_name' => 'Club', PrivacyPolicyKeys::PUBLISHED => true])->call('save')->assertHasNoFormErrors();
        $this->assertSame('<p>Club</p>', $this->shown());
    }

    public function test_going_to_an_own_text_that_shows_nothing_is_refused_after_the_dialog_too(): void
    {
        $this->storeApplied(['content' => '<p>{{nombre}}</p>']);
        $this->store(['legal_entity_name' => 'Asociación Dados']);

        $this->page()->fillForm([PrivacyPolicyKeys::MODE => 'own', 'legal_entity_name' => ''])->call('save')
            ->assertActionMounted('goToOwnText')->callMountedAction()
            ->assertNotified('No se ha guardado nada');

        $this->assertStringContainsString('Montada', (string) $this->shown());
        $this->assertSame('Asociación Dados', $this->settings()->getStored('legal_entity_name'));
    }

    public function test_a_switch_that_was_on_with_nothing_to_show_does_not_stop_the_rest_of_the_page(): void
    {
        $this->store([PrivacyPolicyKeys::PUBLISHED => '1']);

        $this->page()
            ->assertSet('data.'.PrivacyPolicyKeys::PUBLISHED, true)
            ->fillForm(['legal_entity_name' => 'Asociación Dados'])
            ->call('save')->assertHasNoFormErrors()
            ->assertNotified('La política de privacidad no está publicada');

        $this->assertSame('Asociación Dados', $this->settings()->getStored('legal_entity_name'));
        $this->assertSame('1', $this->settings()->getStored(PrivacyPolicyKeys::PUBLISHED), 'Opening the page does not turn it off');
        $this->assertNull($this->shown());
    }

    public function test_applying_the_assembled_policy_keeps_the_own_text_and_going_back_asks_first(): void
    {
        $this->store([PrivacyPolicyKeys::OWN_TEXT => '<p>Mi política</p><p>Segundo párrafo</p>', PrivacyPolicyKeys::PUBLISHED => '1', PrivacyPolicyKeys::ADDENDUM => '<p>Apartado</p>']);

        $page = $this->assembledPage($this->page()->fillForm([PrivacyPolicyKeys::MODE => 'assembled', 'legal_entity_phone' => '600000000']))
            ->callAction($this->action('applyAssembledPolicy'))
            ->assertHasNoFormErrors()
            ->assertNotified('Política montada aplicada')
            ->assertDispatched(AssembledPolicyPreview::CHANGED);

        $this->assertSame(PrivacyPolicyMode::Assembled, $this->mode());
        $this->assertStringContainsString('Primera versión', (string) $this->shown());
        $this->assertStringEndsWith('<p>Apartado</p>', (string) $this->shown());
        $this->assertNotSame('600000000', $this->settings()->getStored('legal_entity_phone'), 'What was not saved is still not saved');
        $this->assertSame([['before_history', 'own', null], ['applied', 'assembled', (string) $this->admin->id]], $this->versions());

        // The same page goes on: saving the rest asks nothing
        $page->call('save')->assertHasNoFormErrors()->assertActionNotMounted('goToOwnText')->assertNotified('Páginas legales guardadas correctamente');
        $this->assertSame('600000000', $this->settings()->getStored('legal_entity_phone'));

        // Back to the own text: nothing is saved until the person has read what the page is going to show
        $back = $this->page()->fillForm([PrivacyPolicyKeys::MODE => 'own', 'legal_entity_phone' => '611111111'])->call('save')
            ->assertActionMounted('goToOwnText')
            ->assertMountedActionModalSee(['pasa a usar el texto propio, que empieza así: "Mi política Segundo párrafo"', 'Las visitas lo verán en cuanto guardes.', 'no se borra']);
        $this->assertStringContainsString('Primera versión', (string) $this->shown());
        $this->assertSame('600000000', $this->settings()->getStored('legal_entity_phone'));

        $back->callMountedAction()->assertHasNoFormErrors()->assertNotified('Páginas legales guardadas correctamente');
        $this->assertSame('<p>Mi política</p><p>Segundo párrafo</p>', $this->shown());
        $this->assertSame('611111111', $this->settings()->getStored('legal_entity_phone'));
        $this->assertSame(['saved', 'own', (string) $this->admin->id], $this->versions()[2]);
        $this->assertNotNull($this->settings()->getStored(PrivacyPolicyKeys::APPLIED_TEXT), 'The assembled one is kept');
    }

    public function test_the_dialog_to_go_to_the_own_text_says_when_the_page_is_left_unpublished(): void
    {
        $this->store([PrivacyPolicyKeys::MODE => 'assembled', PrivacyPolicyKeys::APPLIED_TEXT => '<p>Montada</p>', PrivacyPolicyKeys::PUBLISHED => '1']);

        $this->page()->fillForm([PrivacyPolicyKeys::MODE => 'own', PrivacyPolicyKeys::PUBLISHED => false])->call('save')
            ->assertMountedActionModalSee(['que no tiene nada escrito', 'La página queda sin publicar, así que las visitas no la verán.']);
    }

    public function test_after_applying_the_switch_says_what_there_is_and_the_next_save_does_not_undo_it(): void
    {
        $this->store([PrivacyPolicyKeys::PUBLISHED => '1']);

        $page = $this->assembledPage()
            ->set('data.'.PrivacyPolicyKeys::PUBLISHED, false)
            ->mountAction($this->action('applyAssembledPolicy'))
            ->assertMountedActionModalSee('la verán en cuanto apliques, porque "Publicada" está activado')
            ->callMountedAction()
            ->assertNotified('Política montada aplicada')
            ->assertSet('data.'.PrivacyPolicyKeys::PUBLISHED, true)
            ->assertSet('data.'.PrivacyPolicyKeys::MODE, 'assembled');
        $this->assertNotNull($this->shown());

        $page->call('save')->assertHasNoFormErrors();
        $this->assertNotNull($this->shown());

        // And with the switch off, it stays off
        $this->store([PrivacyPolicyKeys::PUBLISHED => '', PrivacyPolicyKeys::APPLIED_TEXT => '']);
        $this->assembledPage()->mountAction($this->action('applyAssembledPolicy'))
            ->assertMountedActionModalSee('sigue sin estarlo después de aplicar')
            ->callMountedAction()
            ->assertSet('data.'.PrivacyPolicyKeys::PUBLISHED, false);
        $this->assertNull($this->shown());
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

        $this->preview()->assertSee('Lo aplicado es lo mismo que saldría ahora.');
        $this->assembledPage()->assertDontSeeHtml('applyAssembledPolicy');

        $this->answer = $this->assembly('<h2>1. Montada</h2><p>Segunda versión</p>');
        $this->assembledPage()->assertSeeHtml('applyAssembledPolicy');
        $this->preview()->assertSeeHtml('(añadido: </span>Segunda');
        $this->assertStringContainsString('Primera versión', (string) $this->shown());
    }

    public function test_the_panel_never_draws_html_as_it_comes_from_a_module(): void
    {
        $this->store([PrivacyPolicyKeys::MODE => 'assembled', PrivacyPolicyKeys::APPLIED_TEXT => '<p>Vieja</p><img src="x" onerror="alert(1)">']);
        $this->answer = $this->assembly('<p>Nueva</p><script>alert(2)</script><a href="javascript:alert(3)">enlace</a>');

        $this->preview()->assertSee(['Vieja', 'Nueva'])->assertDontSeeHtml(['onerror', '<script>alert(2)', 'javascript:alert(3)']);
    }

    public function test_the_policy_is_taken_from_the_server_and_never_from_the_browser(): void
    {
        $page = $this->assembledPage();
        $this->assertNotNull($page->get('assembly'));

        // A fingerprint nobody put together is nothing
        $page->dispatch(LegalPagesSettings::ASSEMBLED, fingerprint: hash('sha256', 'inventada'))
            ->assertSet('assembly', null)
            ->assertDontSeeHtml('applyAssembledPolicy');
    }

    public function test_while_somebody_else_puts_it_together_the_panel_waits_and_asks_again(): void
    {
        $runner = new InProcessPolicyAssemblyRunner($this->answer(...));
        $this->app->instance(PolicyAssemblyRunnerInterface::class, $runner);
        $lock = Cache::lock('legal_policy_assembly:lock', 60);
        $lock->get();

        $panel = Livewire::test(AssembledPolicyPreview::class)->call('assemble')
            ->assertSee('La política ya se está montando en otra pestaña')
            ->assertSeeHtml('wire:poll.2s="assemble"')
            ->assertNotDispatched(LegalPagesSettings::ASSEMBLED);
        $this->assertSame(0, $runner->runs);

        $lock->release();
        $panel->call('assemble')->assertSee('Primera versión')->assertDontSeeHtml('wire:poll')
            ->assertDispatched(LegalPagesSettings::ASSEMBLED, fingerprint: $this->answer?->fingerprint());
    }

    public function test_the_panel_draws_what_the_page_put_together_or_that_it_could_not(): void
    {
        $this->preview();
        $panel = Livewire::test(AssembledPolicyPreview::class)->assertDontSee('Primera versión')
            ->dispatch(AssembledPolicyPreview::CHANGED, fingerprint: $this->answer?->fingerprint())
            ->assertSee('Primera versión');

        $panel->dispatch(AssembledPolicyPreview::CHANGED)->assertSee('Primera versión');
        $panel->dispatch(AssembledPolicyPreview::CHANGED, failed: true)->assertSee('No se ha podido montar la política.');
    }

    public function test_putting_it_together_never_undoes_what_the_session_got_meanwhile(): void
    {
        $session = $this->app->make('session')->driver();
        $session->start();
        $session->put('before', 'x');
        // What another request writes while this one is busy
        $this->app->instance(PolicyAssemblyRunnerInterface::class, new InProcessPolicyAssemblyRunner(function () use ($session): PolicyAssemblyDTO {
            $session->getHandler()->write($session->getId(), config('session.serialization') === 'json' ? '{"meanwhile":"y"}' : serialize(['meanwhile' => 'y']));

            return $this->assembly();
        }));

        $this->preview()->assertSee('Primera versión');

        $this->assertSame('y', $session->get('meanwhile'));
        $this->assertFalse($session->has('before'));
    }

    public function test_a_policy_that_cannot_be_put_together_is_a_notice_and_nothing_else(): void
    {
        $this->answer = null;

        $this->preview()->assertOk()
            ->assertSee(['No se ha podido montar la política.', 'Volver a montar'])
            ->assertDispatched(LegalPagesSettings::ASSEMBLED, fingerprint: null);
        $this->assembledPage()->assertDontSeeHtml('applyAssembledPolicy')->assertDontSeeHtml('copyToOwnText');
    }

    public function test_what_is_missing_is_named_and_has_to_be_ticked(): void
    {
        $this->answer = $this->assembly(gaps: [new PolicyGapDTO('dice-tower', PolicyGapReason::Unreadable, false), new PolicyGapDTO('forum', PolicyGapReason::NotLoaded, true)]);

        $named = ['dice-tower', 'No se puede leer lo que dice este módulo. La política no dice nada de él.', 'forum', 'En su lugar va un texto general de la web sobre ese módulo.'];
        $this->preview()->assertSee($named);

        $page = $this->assembledPage()
            ->mountAction($this->action('applyAssembledPolicy'))->assertMountedActionModalSee($named)->unmountAction()
            ->callAction($this->action('applyAssembledPolicy'), ['confirmation' => false])
            ->assertHasActionErrors(['confirmation']);
        $this->assertNull($this->settings()->getStored(PrivacyPolicyKeys::APPLIED_TEXT));

        $page->setActionData(['confirmation' => true])->callMountedAction()->assertHasNoActionErrors();
        $this->assertNotNull($this->settings()->getStored(PrivacyPolicyKeys::APPLIED_TEXT));
    }

    public function test_with_the_modules_unread_there_is_nothing_to_apply_nor_to_copy(): void
    {
        $this->answer = $this->assembly(modulesRead: false);

        $this->preview()->assertSee('No se ha podido leer qué módulos tiene el sitio')->assertDontSee('Primera versión');
        $this->assembledPage()->assertDontSeeHtml('applyAssembledPolicy')->assertDontSeeHtml('copyToOwnText');
    }

    public function test_a_policy_that_changed_since_it_was_shown_is_shown_again_without_a_second_process(): void
    {
        $page = $this->assembledPage();
        $other = $this->assembly('<p>Otra política</p>');
        $this->answer = $other;
        $this->forgetLastAnswer();
        $runner = new InProcessPolicyAssemblyRunner($this->answer(...));
        $this->app->instance(PolicyAssemblyRunnerInterface::class, $runner);

        $page->callAction($this->action('applyAssembledPolicy'))
            ->assertNotified('No se ha aplicado nada')
            ->assertDispatched(AssembledPolicyPreview::CHANGED, fingerprint: $other->fingerprint(), failed: false);
        $this->assertNull($this->settings()->getStored(PrivacyPolicyKeys::APPLIED_TEXT));
        $this->assertSame(1, $runner->runs);

        // Now it is what the person has in front, and it is still fresh
        $page->callAction($this->action('applyAssembledPolicy'));
        $this->assertSame('<p>Otra política</p>', $this->settings()->getStored(PrivacyPolicyKeys::APPLIED_TEXT));
        $this->assertSame(1, $runner->runs);
    }

    public function test_applying_when_it_cannot_be_put_together_any_more_asks_only_once(): void
    {
        $page = $this->assembledPage();
        $this->forgetLastAnswer();
        $runner = new InProcessPolicyAssemblyRunner(static fn (): null => null);
        $this->app->instance(PolicyAssemblyRunnerInterface::class, $runner);

        $page->callAction($this->action('applyAssembledPolicy'))
            ->assertNotified('No se ha aplicado nada')
            ->assertDispatched(AssembledPolicyPreview::CHANGED, fingerprint: null, failed: true)
            ->assertDontSeeHtml('applyAssembledPolicy');
        $this->assertSame(1, $runner->runs);
    }

    public function test_copying_to_the_own_text_only_fills_the_editor_with_the_one_that_was_applied(): void
    {
        $this->store([
            PrivacyPolicyKeys::MODE => 'assembled', PrivacyPolicyKeys::APPLIED_TEXT => '<p>Montada {{plazo_baja}}</p>', PrivacyPolicyKeys::ADDENDUM => '<p>Apartado</p>',
            PrivacyPolicyKeys::PUBLISHED => '1', PrivacyPolicyKeys::APPLIED_RECORD => AppliedPolicyRecord::encode($this->assembly(), now()),
        ]);
        $before = $this->shown();

        // What would come out now is another one
        $page = $this->assembledPage()
            ->mountAction($this->action('copyToOwnText'))->assertMountedActionModalSee('con el apartado que tengas guardado')->callMountedAction()
            ->assertHasNoActionErrors()->assertSet('data.'.PrivacyPolicyKeys::MODE, 'own');
        $this->assertSame($before, $this->shown());

        $page->call('save')->assertActionMounted('goToOwnText')->callMountedAction()->assertHasNoFormErrors();
        $this->assertSame(PrivacyPolicyMode::Own, $this->mode());
        $this->assertSame('<p>Montada {{plazo_baja}}</p><p>Apartado</p>', $this->settings()->getStored(PrivacyPolicyKeys::OWN_TEXT));
        $this->assertSame('<p>Montada {{plazo_baja}}</p>', $this->settings()->getStored(PrivacyPolicyKeys::APPLIED_TEXT), 'The assembled one is kept');
    }

    public function test_copying_a_policy_with_something_missing_names_it_and_needs_the_box(): void
    {
        $gaps = [new PolicyGapDTO('dice-tower', PolicyGapReason::NoText, false)];
        $this->answer = $this->assembly(gaps: $gaps);

        // Nothing applied: the one that would come out now
        $this->assembledPage()->mountAction($this->action('copyToOwnText'))
            ->assertMountedActionModalSee(['dice-tower', 'La política que saldría ahora'])
            ->setActionData(['gaps' => false])->callMountedAction()->assertHasActionErrors(['gaps'])
            ->setActionData(['gaps' => true])->callMountedAction()->assertHasNoActionErrors()
            ->assertSet('data.'.PrivacyPolicyKeys::MODE, 'own');

        // The applied one, with what was missing then
        $this->store([PrivacyPolicyKeys::MODE => 'assembled', PrivacyPolicyKeys::APPLIED_TEXT => '<p>Montada</p>', PrivacyPolicyKeys::APPLIED_RECORD => AppliedPolicyRecord::encode($this->assembly(gaps: $gaps), now())]);
        $this->page()->callAction($this->action('copyToOwnText'))->assertHasActionErrors(['gaps'])->assertMountedActionModalSee('dice-tower');

        // And when nobody noted it
        $this->store([PrivacyPolicyKeys::APPLIED_RECORD => '']);
        $this->page()->callAction($this->action('copyToOwnText'))->assertHasActionErrors(['gaps'])->assertMountedActionModalSee('No consta si le faltaba algo');
    }

    public function test_copying_over_a_written_text_needs_the_box_and_keeps_it_in_the_history(): void
    {
        $this->storeApplied(['content' => '<p>Mi política nunca enseñada</p>']);
        $this->app->make(LegalPageVersionsInterface::class)->reviewCurrent(PrivacyPolicyKeys::SLUG);

        $page = $this->page()->callAction($this->action('copyToOwnText'), ['confirmation' => false])->assertHasActionErrors(['confirmation'])
            ->assertMountedActionModalSee('pasa al historial cuando guardes');
        $page->setActionData(['confirmation' => true])->callMountedAction()->assertHasNoActionErrors()
            ->call('save')->callMountedAction()->assertHasNoFormErrors();

        $this->assertSame('<p>Montada</p>', $this->settings()->getStored(PrivacyPolicyKeys::OWN_TEXT));
        $kept = LegalPageVersionModel::query()->where('reason', 'replaced')->sole();
        $this->assertSame(['<p>Mi política nunca enseñada</p>', 'own', false, (string) $this->admin->id], [$kept->content, $kept->kind, $kept->published, $kept->changed_by]);

        // It says nothing of what the page shows: the review has nothing to add
        $this->assertFalse($this->app->make(LegalPageVersionsInterface::class)->reviewCurrent(PrivacyPolicyKeys::SLUG));
    }

    public function test_an_own_text_only_typed_counts_as_written(): void
    {
        $this->storeApplied();

        $this->page()->set('data.'.PrivacyPolicyKeys::OWN_TEXT, '<p>A medio escribir</p>')
            ->callAction($this->action('copyToOwnText'))->assertHasActionErrors(['confirmation']);
    }

    /**
     * @param  array<string, string>  $more
     */
    private function storeApplied(array $more = []): void
    {
        $this->store([
            PrivacyPolicyKeys::MODE => 'assembled',
            PrivacyPolicyKeys::APPLIED_TEXT => '<p>Montada</p>',
            PrivacyPolicyKeys::APPLIED_RECORD => AppliedPolicyRecord::encode($this->assembly(), now()),
            PrivacyPolicyKeys::PUBLISHED => '1',
            ...array_combine(array_map(static fn (string $name): string => 'legal_privacy_'.$name, array_keys($more)), $more),
        ]);
    }

    /**
     * @return array<string, array{string, string, bool}> the mode, the own text and whether the history has it already
     */
    public static function textsToReplace(): array
    {
        return [
            'a draft the page never showed' => ['assembled', '<p>Borrador</p>', false],
            'a draft that is already there' => ['assembled', '<p>Borrador</p>', true],
            'the text in use' => ['own', '<p>Borrador</p>', false],
            'nothing written' => ['assembled', '', false],
        ];
    }

    #[DataProvider('textsToReplace')]
    public function test_restoring_a_version_never_loses_the_own_text(string $mode, string $own, bool $known): void
    {
        $this->storeApplied(['content' => $own, 'mode' => $mode]);
        $old = $this->version('<p>Versión antigua</p>');

        if ($known) {
            $this->version($own);
        }

        $page = Livewire::withQueryParams([LegalPagesSettings::RESTORE_QUERY => LegalPagesSettings::stageRestoration($old->id)])
            ->test(LegalPagesSettings::class)->call('save');

        if ($mode === 'assembled') {
            $page->assertActionMounted('goToOwnText')->callMountedAction()->assertHasNoFormErrors();
        }

        $this->assertSame('<p>Versión antigua</p>', $this->settings()->getStored(PrivacyPolicyKeys::OWN_TEXT));
        $this->assertSame($own === '' ? 0 : 1, LegalPageVersionModel::query()->where('content', '<p>Borrador</p>')->count());
        // The one that takes its place comes after it
        $this->assertSame('restored', array_last($this->versions())[0] ?? null);
        $this->assertSame('restored', LegalPageVersionModel::query()->latestShown(PrivacyPolicyKeys::SLUG)->value('reason'));
    }

    public function test_restoring_a_version_with_a_datum_covered_says_that_and_that_it_is_an_own_text(): void
    {
        $this->storeApplied();
        $version = $this->version('<p>Escriba a '.LegalDatumRedaction::MARK.'</p>');
        $version->forceFill(['kind' => 'assembled', 'redacted_at' => now()])->save();

        Livewire::test(LegalPageHistory::class)->mountAction(TestAction::make('restoreVersion')->table($version))
            ->assertMountedActionModalSee(['la política pasa a "Texto propio"', 'Esta versión tiene un dato retirado']);

        Livewire::withQueryParams([LegalPagesSettings::RESTORE_QUERY => LegalPagesSettings::stageRestoration($version->id)])->test(LegalPagesSettings::class);
        $said = implode(' ', array_map(static fn (array $notice): string => $notice['title'].' '.($notice['body'] ?? ''), $this->notices()));
        $this->assertStringContainsString('Al guardar, la política pasa a "Texto propio"', $said);
        $this->assertStringContainsString('Esta versión tiene un dato retirado', $said);
    }

    public function test_the_text_in_use_is_kept_before_the_restored_one_when_the_history_has_it_written_in_another_way(): void
    {
        $this->store(['legal_entity_name' => 'Asociación Dados', PrivacyPolicyKeys::MODE => 'own', PrivacyPolicyKeys::OWN_TEXT => '<p>Asociación Dados</p>', PrivacyPolicyKeys::PUBLISHED => '1']);
        $this->app->make(LegalPageVersionsInterface::class)->reviewCurrent(PrivacyPolicyKeys::SLUG);
        // It shows the same, so no version was written for it
        $this->store([PrivacyPolicyKeys::OWN_TEXT => '<p>{{nombre}}</p>']);
        $old = $this->version('<p>Versión antigua</p>');

        Livewire::withQueryParams([LegalPagesSettings::RESTORE_QUERY => LegalPagesSettings::stageRestoration($old->id)])->test(LegalPagesSettings::class)
            ->call('save')->assertHasNoFormErrors();

        $this->assertSame(['saved', 'before_history', 'replaced', 'restored'], array_column($this->versions(), 0));
        $this->assertSame('<p>{{nombre}}</p>', LegalPageVersionModel::query()->where('reason', 'replaced')->sole()->content);
    }

    public function test_the_text_in_use_is_kept_also_when_the_page_goes_on_showing_the_same(): void
    {
        $this->storeApplied(['mode' => 'own', 'applied' => '<p>Asociación Dados</p>', 'content' => '<p>{{nombre}}</p>']);
        $this->store(['legal_entity_name' => 'Asociación Dados']);

        $this->page()->callAction($this->action('copyToOwnText'), ['confirmation' => true])->assertHasNoActionErrors()
            ->call('save')->assertHasNoFormErrors();

        $this->assertSame('<p>Asociación Dados</p>', $this->settings()->getStored(PrivacyPolicyKeys::OWN_TEXT));
        $this->assertSame('<p>{{nombre}}</p>', LegalPageVersionModel::query()->where('reason', 'replaced')->sole()->content);
    }

    public function test_a_restored_text_left_aside_never_names_a_version_of_the_assembled_one(): void
    {
        $this->storeApplied(['content' => '<p>Borrador</p>']);
        $old = $this->version('<p>Versión antigua</p>');

        Livewire::withQueryParams([LegalPagesSettings::RESTORE_QUERY => LegalPagesSettings::stageRestoration($old->id)])->test(LegalPagesSettings::class)
            ->fillForm([PrivacyPolicyKeys::MODE => 'assembled', PrivacyPolicyKeys::ADDENDUM => '<p>Apartado nuevo</p>'])
            ->call('save')->assertHasNoFormErrors();

        $this->assertSame(['saved', 'assembled'], array_values(LegalPageVersionModel::query()->latestShown(PrivacyPolicyKeys::SLUG)->firstOrFail()->only(['reason', 'kind'])));
        $this->assertSame(1, LegalPageVersionModel::query()->where('reason', 'replaced')->where('content', '<p>Borrador</p>')->count());
    }

    public function test_a_text_that_cannot_be_kept_is_not_replaced(): void
    {
        $this->storeApplied(['content' => '<p>Borrador</p>']);
        $old = $this->version('<p>Versión antigua</p>');
        $page = Livewire::withQueryParams([LegalPagesSettings::RESTORE_QUERY => LegalPagesSettings::stageRestoration($old->id)])->test(LegalPagesSettings::class)->call('save');
        $versions = Mockery::mock(LegalPageVersionsInterface::class);
        $versions->shouldReceive('keepReplaced')->once()->andThrow(LegalHistoryNotWritableException::unavailable());
        $this->app->instance(LegalPageVersionsInterface::class, $versions);

        $page->callMountedAction()->assertNotified('No se ha guardado nada');

        $this->assertSame('<p>Borrador</p>', $this->settings()->getStored(PrivacyPolicyKeys::OWN_TEXT));
        $this->assertSame(PrivacyPolicyMode::Assembled, $this->mode());
    }

    private function version(string $content): LegalPageVersionModel
    {
        return LegalPageVersionModel::query()->create([
            'id' => (string) Str::uuid7(), 'page' => PrivacyPolicyKeys::SLUG, 'kind' => 'own', 'reason' => 'saved', 'content' => $content, 'rendered' => $content,
            'published' => true, 'fingerprint' => 'x', 'changed_by' => null, 'created_at' => now()->subDay(),
        ]);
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
        $this->assembledPage()->callAction($this->action('applyAssembledPolicy'));

        $older->fillForm(['legal_entity_phone' => '600000000'])->call('save')->assertNotified('Alguien ha cambiado un texto legal mientras tanto');
        $this->assertSame(PrivacyPolicyMode::Assembled, $this->mode());
    }

    public function test_applying_does_not_hide_a_change_somebody_made_to_another_page(): void
    {
        $page = $this->assembledPage();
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
        $page = $this->assembledPage();
        $context = Mockery::mock(ImpersonationContextInterface::class);
        $context->shouldReceive('isActive')->andReturn(true);
        $context->shouldReceive('mode')->andReturn(ImpersonationMode::Simulate);
        $this->app->instance(ImpersonationContextInterface::class, $context);

        $page->callAction($this->action('applyAssembledPolicy'))->assertNotified('No se guarda mientras impersonas');
        $this->assertNull($this->settings()->getStored(PrivacyPolicyKeys::APPLIED_TEXT));
    }

    public function test_only_who_manages_the_pages_puts_the_policy_together(): void
    {
        $panel = Livewire::test(AssembledPolicyPreview::class);
        $page = $this->page();
        $this->actingAs(UserModel::factory()->create());

        $panel->call('assemble')->assertForbidden();
        $page->dispatch(LegalPagesSettings::ASSEMBLED)->assertForbidden();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function actions(): array
    {
        return ['applying' => ['applyAssembledPolicy'], 'copying' => ['copyToOwnText'], 'going to the own text' => ['goToOwnText']];
    }

    #[DataProvider('actions')]
    public function test_whoever_loses_the_permission_with_the_dialog_open_does_nothing(string $action): void
    {
        $this->answer = $this->assembly('<p>Otra</p>');
        $this->storeApplied();
        $page = $this->assembledPage()->mountAction($action === 'goToOwnText' ? $action : $this->action($action));
        $this->actingAs(UserModel::factory()->create());

        $page->callMountedAction()->assertForbidden();
        $this->assertSame('<p>Montada</p>', $this->settings()->getStored(PrivacyPolicyKeys::APPLIED_TEXT));
        $this->assertSame(PrivacyPolicyMode::Assembled, $this->mode());
    }

    public function test_each_of_them_asks_for_the_permission_itself_and_not_only_the_page(): void
    {
        $this->answer = $this->assembly('<p>Otra</p>');
        $this->storeApplied();
        $page = $this->assembledPage()->instance();
        $this->actingAs(UserModel::factory()->create());

        foreach (['applyAssembledPolicy' => [true], 'copyToOwnText' => [true, true], 'persist' => [[]], 'takeAssembly' => []] as $method => $arguments) {
            try {
                (new ReflectionMethod(LegalPagesSettings::class, $method))->invoke($page, ...$arguments);
                $this->fail($method.' ran');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }

        $this->assertSame('<p>Montada</p>', $this->settings()->getStored(PrivacyPolicyKeys::APPLIED_TEXT));
    }

    public function test_the_server_asks_for_both_boxes_whatever_the_dialog_did(): void
    {
        $this->storeApplied(['content' => '<p>Mi política</p>', 'applied_record' => '']);
        $copy = new ReflectionMethod(LegalPagesSettings::class, 'copyToOwnText');

        foreach ([[false, true], [true, false]] as $boxes) {
            try {
                $copy->invoke($this->page()->instance(), ...$boxes);
                $this->fail('It was copied');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }
    }

    public function test_looking_at_the_policy_works_in_a_read_only_impersonation(): void
    {
        $rule = $this->app->make(PanelReadOnlyRule::class);
        $panel = $this->app->make(AssembledPolicyPreview::class);

        foreach (['assemble', 'assembleAgain', 'pageChanged'] as $method) {
            $this->assertTrue($rule->allows($panel, $method, []), $method);
        }

        $this->assertTrue($rule->allows($this->page()->instance(), 'takeAssembly', []));
        $this->assertFalse($rule->allows($this->page()->instance(), 'save', []));
    }

    public function test_the_section_nobody_edited_stays_as_it_was_stored(): void
    {
        // The editor would write it in another way
        $stored = "<p>Apartado</p>\r\n<p>Dos</p>";
        $this->storeApplied(['addendum' => $stored]);

        $this->page()->fillForm(['legal_entity_phone' => '600000000'])->call('save')->assertHasNoFormErrors();
        $this->assertSame($stored, $this->settings()->getStored(PrivacyPolicyKeys::ADDENDUM));
        $this->assertSame([], $this->versions());
    }

    public function test_the_history_compares_with_the_current_policy_drawn_as_its_kind(): void
    {
        $this->app->setLocale('en');
        $this->store([PrivacyPolicyKeys::MODE => 'assembled', PrivacyPolicyKeys::APPLIED_TEXT => '<p>{{plazo_baja}}</p>']);
        $spanish = $this->app->make(LegalTextRendererInterface::class)->render('<p>{{plazo_baja}}</p>', LegalTextKind::Assembled);
        $this->assertNotSame($spanish, $this->app->make(LegalTextRendererInterface::class)->render('<p>{{plazo_baja}}</p>'));

        Livewire::test(LegalPageHistory::class)
            ->mountAction(TestAction::make('compareVersion')->table($this->version($spanish)))
            ->assertMountedActionModalSee(__('filament.pages.legal.history.compare_same'));
    }

    public function test_a_version_of_an_assembled_policy_comes_back_as_own_text_and_the_history_says_so(): void
    {
        $this->store([PrivacyPolicyKeys::PUBLISHED => '']);
        $this->assembledPage()->callAction($this->action('applyAssembledPolicy'));
        $version = LegalPageVersionModel::query()->where('kind', 'assembled')->sole();

        Livewire::test(LegalPageHistory::class)
            ->assertSee(['Política montada aplicada', 'Política montada'])
            ->mountAction(TestAction::make('restoreVersion')->table($version))
            ->assertMountedActionModalSee(['la política pasa a "Texto propio"', 'Si ya había un texto propio guardado, pasa al historial.']);

        Livewire::withQueryParams([LegalPagesSettings::RESTORE_QUERY => LegalPagesSettings::stageRestoration($version->id)])
            ->test(LegalPagesSettings::class)
            ->assertSet('data.'.PrivacyPolicyKeys::MODE, 'own')
            ->call('save')->callMountedAction()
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

    public function test_the_notice_of_the_labels_shows_them_as_text(): void
    {
        $this->store([PrivacyPolicyKeys::OWN_TEXT => '<p>{{&lt;img src=x&gt;}}</p>']);

        $this->page()->call('save');

        $this->assertStringContainsString('{{&lt;img src=x&gt;}}', (string) (array_column($this->notices(), 'body', 'title')['Hay etiquetas que no existen'] ?? ''));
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
