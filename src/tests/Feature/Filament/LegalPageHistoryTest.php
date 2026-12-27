<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Legal\DTOs\LegalPageSnapshotDTO;
use App\Application\Legal\Services\LegalPageVersionsInterface;
use App\Application\Legal\Services\PrivacyPolicyTemplateInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Filament\Pages\Settings\LegalDatumCovering;
use App\Filament\Pages\Settings\LegalPageHistory;
use App\Filament\Pages\Settings\LegalPagesSettings;
use App\Infrastructure\Persistence\Eloquent\Models\LegalPageVersionCoveringModel;
use App\Infrastructure\Persistence\Eloquent\Models\LegalPageVersionModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Component;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Mockery;
use RuntimeException;
use Tests\Support\Authorization\CreatesUsersWithPermissions;
use Tests\Support\Time\UsesUtcStorage;
use Tests\TestCase;

final class LegalPageHistoryTest extends TestCase
{
    use CreatesUsersWithPermissions;
    use LazilyRefreshDatabase;
    use UsesUtcStorage;

    private const string PAGE = 'politica-de-privacidad';

    private UserModel $admin;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('es');
        Filament::setCurrentPanel('admin');
        $this->admin = UserModel::factory()->admin()->create();
        $this->actingAs($this->admin);
    }

    private function version(string $content, string $page = self::PAGE, ?string $by = null, ?string $at = null): LegalPageVersionModel
    {
        return LegalPageVersionModel::query()->create([
            'id' => (string) Str::uuid7(), 'page' => $page, 'kind' => 'own', 'reason' => 'saved', 'content' => $content,
            'rendered' => $content, 'published' => true, 'fingerprint' => str_repeat('a', 64), 'changed_by' => $by,
            'created_at' => $at ?? now()->subDay(),
        ]);
    }

    public function test_only_who_manages_the_pages_gets_in(): void
    {
        $this->actingAs(UserModel::factory()->create());
        $this->get(LegalPageHistory::getUrl())->assertForbidden();

        $this->actingAs(UserModel::factory()->editor()->create());
        $this->get(LegalPageHistory::getUrl())->assertForbidden();

        $this->actingAs($this->admin);
        $this->get(LegalPageHistory::getUrl())->assertOk();
    }

    public function test_the_list_shows_the_versions_of_one_page_and_never_loads_the_texts(): void
    {
        $mine = $this->version('<p>Texto secreto de la privacidad</p>', by: $this->admin->id);
        $other = $this->version('<p>Del aviso</p>', 'aviso-legal');
        DB::enableQueryLog();

        $list = Livewire::test(LegalPageHistory::class)
            ->assertCanSeeTableRecords([$mine])
            ->assertCanNotSeeTableRecords([$other])
            ->assertSee('Guardado en el editor')
            ->assertDontSee('Texto secreto de la privacidad');

        $selects = array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $sql): bool => str_contains($sql, 'legal_page_versions') && str_starts_with($sql, 'select'));
        $this->assertNotSame([], $selects);

        foreach ($selects as $sql) {
            $this->assertDoesNotMatchRegularExpression('/"?(content|rendered)"?\s*(,|from)/i', $sql, 'A list never loads the texts');
            $this->assertStringNotContainsString('.*', explode(' from ', $sql)[0]);
        }

        $list->filterTable('page', 'aviso-legal')->assertCanSeeTableRecords([$other])->assertCanNotSeeTableRecords([$mine]);
    }

    public function test_the_list_is_paginated(): void
    {
        $versions = [];

        for ($i = 0; $i < 12; $i++) {
            $versions[] = $this->version('<p>Texto '.$i.'</p>', at: now()->subHours($i + 1)->toDateTimeString());
        }

        Livewire::test(LegalPageHistory::class)
            ->assertCountTableRecords(12)
            ->assertCanSeeTableRecords(array_slice($versions, 0, 10))
            ->assertCanNotSeeTableRecords(array_slice($versions, 10))
            ->call('gotoPage', 2, 'page')
            ->assertCanSeeTableRecords(array_slice($versions, 10))
            ->assertCanNotSeeTableRecords(array_slice($versions, 0, 10));
    }

    public function test_a_version_can_be_seen_with_what_the_page_showed(): void
    {
        $version = $this->version('<p>Lo que decía la página</p><script>alert(1)</script>');

        Livewire::test(LegalPageHistory::class)
            ->mountAction(TestAction::make('viewVersion')->table($version))
            ->assertMountedActionModalSee('Lo que decía la página')
            ->assertMountedActionModalDontSee('alert(1)');
    }

    public function test_a_version_is_compared_with_the_text_now_saved(): void
    {
        $this->app->make(SettingsServiceInterface::class)->set('legal_privacy_content', '<p>Se guarda 7 años</p>');
        $version = $this->version('<p>Se guarda 5 años</p>');

        Livewire::test(LegalPageHistory::class)
            ->mountAction(TestAction::make('compareVersion')->table($version))
            ->assertMountedActionModalSee(['(quitado: ', '(añadido: ', 'Se guarda']);
    }

    public function test_restoring_only_opens_the_text_in_the_editor_and_saves_nothing(): void
    {
        $settings = $this->app->make(SettingsServiceInterface::class);
        $settings->set('legal_privacy_content', '<p>Texto de ahora</p>');
        $settings->set('legal_privacy_published', '1');
        $version = $this->version('<p>Texto antiguo</p>');

        Str::createRandomStringsUsing(static fn (): string => 'codigo-fijo-para-la-prueba-de-restaurar-00');

        try {
            Livewire::test(LegalPageHistory::class)
                ->callAction(TestAction::make('restoreVersion')->table($version))
                ->assertRedirect(LegalPagesSettings::getUrl([LegalPagesSettings::RESTORE_QUERY => 'codigo-fijo-para-la-prueba-de-restaurar-00']));
        } finally {
            Str::createRandomStringsNormally();
        }

        $this->assertSame($version->id, Cache::get(LegalPagesSettings::restoreCacheKey('codigo-fijo-para-la-prueba-de-restaurar-00')), 'The editor takes it from the cache');
        $this->assertStringNotContainsString($version->id, LegalPagesSettings::restoreCacheKey('codigo-fijo-para-la-prueba-de-restaurar-00'), 'Nothing in the key is in the clear');

        $this->assertSame('<p>Texto de ahora</p>', $settings->getStored('legal_privacy_content'));
        $this->assertSame(1, LegalPageVersionModel::query()->count());
    }

    public function test_the_editor_opens_with_the_restored_text_and_saves_it_as_a_restored_version(): void
    {
        $settings = $this->app->make(SettingsServiceInterface::class);
        $versions = $this->app->make(LegalPageVersionsInterface::class);
        $versions->recordChange(self::PAGE, new LegalPageSnapshotDTO('', false), new LegalPageSnapshotDTO('<p>Texto antiguo</p>', true), null);
        $settings->set('legal_privacy_content', '<p>Texto antiguo</p>');
        $settings->set('legal_privacy_published', '1');
        $old = LegalPageVersionModel::query()->firstOrFail();
        $settings->set('legal_privacy_content', '<p>Texto de ahora</p>');
        $versions->recordChange(self::PAGE, new LegalPageSnapshotDTO('<p>Texto antiguo</p>', true), new LegalPageSnapshotDTO('<p>Texto de ahora</p>', true), (string) $this->admin->id);

        $page = $this->openingRestored($old->id)
            ->assertSet('data.legal_privacy_published', true)
            ->assertSet('restoredPage', self::PAGE);
        $this->assertStringContainsString('Texto antiguo', $this->editorText($page->instance()));

        $this->assertSame('<p>Texto de ahora</p>', $settings->getStored('legal_privacy_content'), 'Nothing is saved by opening it');

        $page->call('save');

        $this->assertSame('<p>Texto antiguo</p>', $settings->getStored('legal_privacy_content'));
        $last = LegalPageVersionModel::query()->where('page', self::PAGE)->orderByDesc('created_at')->orderByDesc('id')->first();
        $this->assertSame('restored', $last?->reason);
    }

    public function test_saving_a_restored_policy_forgets_the_template_version_so_the_new_one_is_offered_again(): void
    {
        $settings = $this->app->make(SettingsServiceInterface::class);
        $template = $this->app->make(PrivacyPolicyTemplateInterface::class);
        $settings->set('legal_privacy_content', '<p>Texto de ahora, de una plantilla distinta</p>');
        $template->markCurrentVersionApplied();
        $template->dismissCurrentVersion();
        $this->assertFalse($template->newerTemplateAvailable(), 'The site has dealt with the current template');
        $old = $this->version('<p>Texto antiguo</p>');

        $this->openingRestored($old->id)
            ->call('save');

        $this->assertSame('<p>Texto antiguo</p>', $settings->getStored('legal_privacy_content'));
        $this->assertSame('0', $settings->getStored('legal_privacy_template_version'));
        $this->assertSame('0', $settings->getStored('legal_privacy_template_dismissed'));
        $this->assertTrue($template->newerTemplateAvailable(), 'The old text is offered the new template again');

        // Applying it afterwards notes it as always
        $template->markCurrentVersionApplied();
        $this->assertSame((string) $template->currentVersion(), $settings->getStored('legal_privacy_template_version'));
    }

    public function test_a_restored_policy_edited_before_saving_also_forgets_the_template_version(): void
    {
        $settings = $this->app->make(SettingsServiceInterface::class);
        $template = $this->app->make(PrivacyPolicyTemplateInterface::class);
        $settings->set('legal_privacy_content', '<p>Texto de ahora, de una plantilla distinta</p>');
        $template->markCurrentVersionApplied();
        $old = $this->version('<p>Texto antiguo</p>');

        $this->openingRestored($old->id)
            ->set('data.legal_privacy_content', '<p>Texto antiguo, retocado</p>')
            ->call('save');

        $this->assertSame('<p>Texto antiguo, retocado</p>', $settings->getStored('legal_privacy_content'));
        $this->assertSame('saved', LegalPageVersionModel::query()->where('page', self::PAGE)->orderByDesc('created_at')->orderByDesc('id')->first()?->reason, 'Edited, so it is a new text');
        $this->assertSame('0', $settings->getStored('legal_privacy_template_version'));
        $this->assertTrue($template->newerTemplateAvailable());
    }

    public function test_a_save_that_restores_nothing_leaves_the_template_version_alone(): void
    {
        $settings = $this->app->make(SettingsServiceInterface::class);
        $template = $this->app->make(PrivacyPolicyTemplateInterface::class);
        $settings->set('legal_privacy_content', '<p>Texto de ahora</p>');
        $template->markCurrentVersionApplied();

        Livewire::test(LegalPagesSettings::class)
            ->set('data.legal_entity_phone', '600000000')
            ->call('save');

        $this->assertSame((string) $template->currentVersion(), $settings->getStored('legal_privacy_template_version'));
    }

    public function test_a_restored_text_that_was_edited_afterwards_is_a_new_text(): void
    {
        $this->app->make(SettingsServiceInterface::class)->set('legal_privacy_content', '<p>Texto de ahora</p>');
        $old = $this->version('<p>Texto antiguo</p>');

        $this->openingRestored($old->id)
            ->set('data.legal_privacy_content', '<p>Texto antiguo, corregido</p>')
            ->call('save');

        $this->assertSame('saved', LegalPageVersionModel::query()->where('page', self::PAGE)->orderByDesc('created_at')->orderByDesc('id')->first()?->reason);
    }

    public function test_an_unknown_version_to_restore_changes_nothing(): void
    {
        $settings = $this->app->make(SettingsServiceInterface::class);
        $settings->set('legal_privacy_content', '<p>Texto de ahora</p>');

        $page = $this->openingRestored((string) Str::uuid())
            ->assertSet('restoredVersion', '');
        $this->assertStringContainsString('Texto de ahora', $this->editorText($page->instance()));
    }

    public function test_covering_a_datum_has_its_own_page_for_the_administration_alone(): void
    {
        Livewire::test(LegalPageHistory::class)->assertActionVisible('coverDatum')->assertActionHasUrl('coverDatum', LegalDatumCovering::getUrl());

        $this->actingAs($this->editorWithPermissions(['admin.access', 'pages.manage']));

        Livewire::test(LegalPageHistory::class)->assertActionHidden('coverDatum');
    }

    public function test_a_covered_version_says_every_time_and_warns_before_restoring_and_in_the_editor(): void
    {
        $second = UserModel::factory()->create(['display_name' => 'Luis']);
        $version = $this->version('<p>Escriba a [dato retirado]</p>');
        $version->forceFill(['redacted_at' => '2027-01-03 12:00:00'])->save();

        foreach ([[$this->admin->id, '2027-01-01 12:00:00'], [$second->id, '2027-01-03 12:00:00'], [null, '2027-01-03 12:00:00']] as [$account, $day]) {
            LegalPageVersionCoveringModel::query()->create(['id' => (string) Str::uuid7(), 'version_id' => $version->id, 'covered_by' => $account, 'covered_at' => $day]);
        }

        Livewire::test(LegalPageHistory::class)
            ->assertSee('Dato retirado el 03/01/2027')
            ->mountAction(TestAction::make('restoreVersion')->table($version))
            ->assertMountedActionModalSee('[dato retirado]');

        Livewire::test(LegalPageHistory::class)
            ->mountAction(TestAction::make('viewVersion')->table($version))
            ->assertMountedActionModalSee(['01/01/2027 (', '03/01/2027 (Luis)', '03/01/2027 ('.__('filament.pages.legal.history.erased_actor').')']);

        $this->openingRestored($version->id)->assertNotified(Notification::make()
            ->title(__('filament.pages.legal.history.restored.covered_body', ['mark' => '[dato retirado]']))
            ->warning()
            ->persistent());
    }

    /**
     * @return Testable<Component>
     */
    private function openingRestored(string $id): Testable
    {
        return Livewire::withQueryParams([LegalPagesSettings::RESTORE_QUERY => LegalPagesSettings::stageRestoration($id)])->test(LegalPagesSettings::class);
    }

    public function test_a_version_left_for_the_editor_is_used_once(): void
    {
        $this->app->make(SettingsServiceInterface::class)->set('legal_privacy_content', '<p>Texto de ahora</p>');
        $old = $this->version('<p>Texto antiguo</p>');
        $code = LegalPagesSettings::stageRestoration($old->id);

        Livewire::withQueryParams([LegalPagesSettings::RESTORE_QUERY => $code])->test(LegalPagesSettings::class)->assertSet('restoredVersion', $old->id)->assertSet('restoreCode', '');
        $this->assertFalse(Cache::has(LegalPagesSettings::restoreCacheKey($code)));

        // The address is clean after a reload, so a code that comes again is a failure, and it says so
        session()->forget('filament.notifications');
        $again = Livewire::withQueryParams([LegalPagesSettings::RESTORE_QUERY => $code])->test(LegalPagesSettings::class)->assertSet('restoredVersion', '')->assertNotified('No se ha podido abrir esa versión. Vuelve al historial y restáurala otra vez.');
        $this->assertStringContainsString('Texto de ahora', $this->editorText($again->instance()));

        // With no code in the address there is nothing to say
        session()->forget('filament.notifications');
        Livewire::withQueryParams([])->test(LegalPagesSettings::class)->assertSet('restoredVersion', '')->assertNotNotified();
    }

    public function test_two_tabs_restoring_at_once_each_get_their_own_version(): void
    {
        $this->app->make(SettingsServiceInterface::class)->set('legal_privacy_content', '<p>Texto de ahora</p>');
        $one = $this->version('<p>Texto de la primera</p>');
        $two = $this->version('<p>Texto de la segunda</p>');
        $codeOne = LegalPagesSettings::stageRestoration($one->id);
        $codeTwo = LegalPagesSettings::stageRestoration($two->id);

        $this->assertNotSame($codeOne, $codeTwo);
        Livewire::withQueryParams([LegalPagesSettings::RESTORE_QUERY => $codeTwo])->test(LegalPagesSettings::class)->assertSet('restoredVersion', $two->id);
        Livewire::withQueryParams([LegalPagesSettings::RESTORE_QUERY => $codeOne])->test(LegalPagesSettings::class)->assertSet('restoredVersion', $one->id);
    }

    public function test_a_version_nobody_asks_for_does_not_turn_up_in_a_later_opening(): void
    {
        $this->app->make(SettingsServiceInterface::class)->set('legal_privacy_content', '<p>Texto de ahora</p>');
        $old = $this->version('<p>Texto antiguo</p>');
        LegalPagesSettings::stageRestoration($old->id);

        $page = Livewire::test(LegalPagesSettings::class)->assertSet('restoredVersion', '')->assertNotNotified();
        $this->assertStringContainsString('Texto de ahora', $this->editorText($page->instance()));
    }

    public function test_a_code_that_is_old_or_was_never_given_opens_the_current_text_and_says_so(): void
    {
        $this->app->make(SettingsServiceInterface::class)->set('legal_privacy_content', '<p>Texto de ahora</p>');
        $old = $this->version('<p>Texto antiguo</p>');
        $message = 'No se ha podido abrir esa versión. Vuelve al historial y restáurala otra vez.';

        Livewire::withQueryParams([LegalPagesSettings::RESTORE_QUERY => 'un-codigo-que-nadie-dio'])->test(LegalPagesSettings::class)->assertSet('restoredVersion', '')->assertNotified($message);

        $code = LegalPagesSettings::stageRestoration($old->id);
        $this->travel(6)->minutes();
        session()->forget('filament.notifications');
        Livewire::withQueryParams([LegalPagesSettings::RESTORE_QUERY => $code])->test(LegalPagesSettings::class)->assertSet('restoredVersion', '')->assertNotified($message);
    }

    public function test_a_code_does_not_open_anything_in_another_session(): void
    {
        $this->app->make(SettingsServiceInterface::class)->set('legal_privacy_content', '<p>Texto de ahora</p>');
        $old = $this->version('<p>Texto antiguo</p>');
        $code = LegalPagesSettings::stageRestoration($old->id);

        // Signing out and in gives the session a new identifier: another account never gets what was left for this one
        session()->migrate(true);

        Livewire::withQueryParams([LegalPagesSettings::RESTORE_QUERY => $code])->test(LegalPagesSettings::class)->assertSet('restoredVersion', '')->assertNotified('No se ha podido abrir esa versión. Vuelve al historial y restáurala otra vez.');
    }

    public function test_a_cache_that_fails_says_it_could_not_open_it_and_never_an_error(): void
    {
        $this->app->make(SettingsServiceInterface::class)->set('legal_privacy_content', '<p>Texto de ahora</p>');
        $old = $this->version('<p>Texto antiguo</p>');
        $code = LegalPagesSettings::stageRestoration($old->id);

        // The rest of the panel keeps its cache (settings read it too): only the codes for the editor fail.
        $broken = new class(new ArrayStore) extends CacheRepository
        {
            public function store(): static
            {
                return $this;
            }

            /** @param  array<int|string, mixed>|string  $key */
            public function pull($key, $default = null)
            {
                throw new RuntimeException('cache down');
            }

            /** @param  array<int|string, mixed>|string  $key */
            public function put($key, $value, $ttl = null)
            {
                if (is_string($key) && str_starts_with($key, 'legal_pages.restore:')) {
                    throw new RuntimeException('cache down');
                }

                return parent::put($key, $value, $ttl);
            }
        };
        Cache::swap($broken);

        Livewire::withQueryParams([LegalPagesSettings::RESTORE_QUERY => $code])->test(LegalPagesSettings::class)->assertSet('restoredVersion', '')->assertNotified('No se ha podido abrir esa versión. Vuelve al historial y restáurala otra vez.');

        session()->forget('filament.notifications');
        Livewire::test(LegalPageHistory::class)
            ->callAction(TestAction::make('restoreVersion')->table($old))
            ->assertNoRedirect()
            ->assertNotified('No se ha podido abrir esa versión. Vuelve al historial y restáurala otra vez.');
    }

    public function test_restoring_while_impersonating_says_it_cannot_be_done_and_leaves_nothing_waiting(): void
    {
        $this->app->instance(ImpersonationContextInterface::class, tap(Mockery::mock(ImpersonationContextInterface::class), static function ($mock): void {
            $mock->shouldReceive('isActive')->andReturn(true);
            $mock->shouldReceive('mode')->andReturn(ImpersonationMode::ReadOnly);
        }));
        $version = $this->version('<p>Texto antiguo</p>');

        Livewire::test(LegalPageHistory::class)
            ->callAction(TestAction::make('restoreVersion')->table($version))
            ->assertNoRedirect()
            ->assertNotified('No se puede restaurar mientras impersonas, porque no se guardaría nada. Vuelve a tu cuenta y hazlo desde ahí.');

    }

    public function test_an_action_called_with_no_row_does_nothing_and_fails_closed(): void
    {
        $this->version('<p>Texto antiguo</p>');
        $list = Livewire::test(LegalPageHistory::class);

        foreach (['viewVersion', 'compareVersion', 'restoreVersion'] as $name) {
            foreach ([null, ''] as $key) {
                $list->call('mountAction', $name, [], ['table' => true, 'recordKey' => $key]);
                $this->assertEmpty($list->get('mountedActions'), $name.' with no row is not mounted');
            }
        }

        $list->assertOk();
    }

    public function test_the_comparison_does_not_warn_of_changes_that_the_editor_never_saves(): void
    {
        // The templates of the core come with line breaks between blocks that the editor does not keep
        $this->app->make(SettingsServiceInterface::class)->set('legal_privacy_content', '<h2>Datos</h2><p>Uno</p><ul><li>a</li><li>b</li></ul>');
        $version = $this->version("<h2>Datos</h2>\n<p>Uno</p>\n<ul>\n  <li>a</li>\n  <li>b</li>\n</ul>");

        Livewire::test(LegalPageHistory::class)
            ->mountAction(TestAction::make('compareVersion')->table($version))
            ->assertMountedActionModalSee('Esta versión dice lo mismo que el texto actual.')
            ->assertMountedActionModalDontSee('Las palabras son las mismas');
    }

    public function test_a_heading_turned_into_a_paragraph_is_still_told(): void
    {
        $this->app->make(SettingsServiceInterface::class)->set('legal_privacy_content', '<p>Datos</p><p>Uno</p>');
        $version = $this->version("<h2>Datos</h2>\n<p>Uno</p>");

        Livewire::test(LegalPageHistory::class)
            ->mountAction(TestAction::make('compareVersion')->table($version))
            ->assertMountedActionModalSee('Las palabras son las mismas, pero cambian enlaces, imágenes o formato.');
    }

    public function test_what_is_restored_is_the_text_as_written_not_the_page_as_shown(): void
    {
        $this->app->make(SettingsServiceInterface::class)->set('legal_privacy_content', '<p>Texto de ahora</p>');
        $old = $this->version('<p>Escriba a {{nombre}}</p>');
        $old->forceFill(['rendered' => '<p>Escriba a Asociación de ejemplo</p>'])->save();

        $page = $this->openingRestored($old->id);

        $this->assertStringContainsString('{{nombre}}', $this->editorText($page->instance()));
        $this->assertStringNotContainsString('Asociación de ejemplo', $this->editorText($page->instance()));
    }

    public function test_restoring_another_page_leaves_the_template_version_of_the_policy_alone(): void
    {
        $settings = $this->app->make(SettingsServiceInterface::class);
        $template = $this->app->make(PrivacyPolicyTemplateInterface::class);
        $template->markCurrentVersionApplied();
        $settings->set('legal_privacy_content', '<p>Política propia, de otra plantilla</p>');
        $settings->set('legal_notice_content', '<p>Aviso de ahora</p>');
        $old = $this->version('<p>Aviso antiguo</p>', 'aviso-legal');

        $this->openingRestored($old->id)->call('save');

        $this->assertSame('<p>Aviso antiguo</p>', $settings->getStored('legal_notice_content'));
        $this->assertSame((string) $template->currentVersion(), $settings->getStored('legal_privacy_template_version'));
    }

    public function test_the_actions_are_refused_again_when_they_run(): void
    {
        $version = $this->version('<p>Texto antiguo</p>');
        $list = Livewire::test(LegalPageHistory::class);

        // The permission goes away after the page was opened
        $this->actingAs(UserModel::factory()->create());

        $page = $list->instance();
        $this->assertInstanceOf(LegalPageHistory::class, $page);

        foreach (['viewVersion', 'compareVersion', 'restoreVersion'] as $name) {
            $action = $page->getTable()->getAction($name);

            $this->assertNotNull($action, $name);
            $this->assertTrue($action->record($version)->isHidden(), $name.' is for who manages the pages, whenever it runs');
        }
    }

    public function test_a_row_key_that_is_not_an_id_is_no_row(): void
    {
        $page = Livewire::test(LegalPageHistory::class)->instance();
        $this->assertInstanceOf(LegalPageHistory::class, $page);

        $this->assertNull($page->getTableRecord('no-es-un-id'));
        $this->assertNull($page->getTableRecord("1' or '1'='1"));
    }

    public function test_the_dates_are_shown_in_the_zone_of_the_site(): void
    {
        $this->useUtcStorage();
        config(['app.display_timezone' => 'Asia/Tokyo']);
        $version = $this->version('<p>Texto</p>', at: '2026-06-15 10:00:00');

        Livewire::test(LegalPageHistory::class)
            ->assertSee('15/06/2026 19:00')
            ->mountAction(TestAction::make('viewVersion')->table($version))
            ->assertMountedActionModalSee('15/06/2026 19:00');
    }

    public function test_an_account_that_was_deactivated_is_still_named(): void
    {
        $gone = UserModel::factory()->create(['display_name' => 'Persona de baja']);
        $version = $this->version('<p>Texto</p>', by: $gone->id);
        $gone->delete();

        Livewire::test(LegalPageHistory::class)
            ->assertSee('Persona de baja')
            ->assertDontSee('Cuenta que ya no existe')
            ->mountAction(TestAction::make('viewVersion')->table($version))
            ->assertMountedActionModalSee('Persona de baja');
    }

    public function test_the_comparison_tells_when_only_a_link_an_image_or_the_format_changes(): void
    {
        $settings = $this->app->make(SettingsServiceInterface::class);
        $settings->set('legal_privacy_content', '<p>Escriba a <a href="https://ejemplo.org/nuevo">esta dirección</a></p>');
        $version = $this->version('<p>Escriba a <a href="https://ejemplo.org/viejo">esta dirección</a></p>');

        Livewire::test(LegalPageHistory::class)
            ->mountAction(TestAction::make('compareVersion')->table($version))
            ->assertMountedActionModalSee('Las palabras son las mismas, pero cambian enlaces, imágenes o formato.')
            ->assertMountedActionModalDontSee('Esta versión dice lo mismo que el texto actual.');

        $settings->set('legal_privacy_content', '<p>Escriba a <a href="https://ejemplo.org/viejo">esta dirección</a></p>');

        Livewire::test(LegalPageHistory::class)
            ->mountAction(TestAction::make('compareVersion')->table($version))
            ->assertMountedActionModalSee('Esta versión dice lo mismo que el texto actual.');
    }

    public function test_the_restore_dialog_says_what_it_does(): void
    {
        $version = $this->version('<p>Texto antiguo</p>');

        Livewire::test(LegalPageHistory::class)
            ->mountAction(TestAction::make('restoreVersion')->table($version))
            ->assertMountedActionModalSee(['No se guarda ni se publica nada hasta que pulses Guardar', 'otra pestaña']);
    }

    public function test_a_version_that_was_not_published_does_not_say_the_visitors_saw_it(): void
    {
        $version = $this->version('<p>Borrador</p>');
        $version->forceFill(['published' => false])->save();

        Livewire::test(LegalPageHistory::class)
            ->mountAction(TestAction::make('viewVersion')->table($version))
            ->assertMountedActionModalSee('no estaba publicada')
            ->assertMountedActionModalDontSee('tal como lo veían las visitas');
    }

    public function test_the_history_button_opens_another_tab(): void
    {
        $page = Livewire::test(LegalPagesSettings::class)->instance();
        $this->assertInstanceOf(LegalPagesSettings::class, $page);
        $action = $page->getAction('history');

        $this->assertNotNull($action);
        $this->assertTrue($action->shouldOpenUrlInNewTab());
    }

    private function editorText(mixed $page): string
    {
        $this->assertInstanceOf(LegalPagesSettings::class, $page);

        return (string) $page->form->getState()['legal_privacy_content'];
    }
}
