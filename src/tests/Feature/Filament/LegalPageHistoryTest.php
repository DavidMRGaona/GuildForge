<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Legal\DTOs\LegalPageSnapshotDTO;
use App\Application\Legal\Services\LegalPageVersionsInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Filament\Pages\Settings\LegalPageHistory;
use App\Filament\Pages\Settings\LegalPagesSettings;
use App\Infrastructure\Persistence\Eloquent\Models\LegalPageVersionModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery;
use Tests\Support\Authorization\CreatesUsersWithPermissions;
use Tests\TestCase;

final class LegalPageHistoryTest extends TestCase
{
    use CreatesUsersWithPermissions;
    use LazilyRefreshDatabase;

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

    /** A newer version, so the one under test is not the latest of its page, which is not covered */
    private function newest(string $page = self::PAGE): void
    {
        $this->version('<p>Sin datos</p>', $page, at: now()->addHour()->toDateTimeString());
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

        Livewire::test(LegalPageHistory::class)
            ->callAction(TestAction::make('restoreVersion')->table($version))
            ->assertRedirect(LegalPagesSettings::getUrl([LegalPagesSettings::RESTORE_QUERY => $version->id]));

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

        $page = Livewire::withQueryParams([LegalPagesSettings::RESTORE_QUERY => $old->id])
            ->test(LegalPagesSettings::class)
            ->assertSet('data.legal_privacy_published', true)
            ->assertSet('restoredPage', self::PAGE);
        $this->assertStringContainsString('Texto antiguo', $this->editorText($page->instance()));

        $this->assertSame('<p>Texto de ahora</p>', $settings->getStored('legal_privacy_content'), 'Nothing is saved by opening it');

        $page->call('save');

        $this->assertSame('<p>Texto antiguo</p>', $settings->getStored('legal_privacy_content'));
        $last = LegalPageVersionModel::query()->where('page', self::PAGE)->orderByDesc('created_at')->orderByDesc('id')->first();
        $this->assertSame('restored', $last?->reason);
    }

    public function test_a_restored_text_that_was_edited_afterwards_is_a_new_text(): void
    {
        $this->app->make(SettingsServiceInterface::class)->set('legal_privacy_content', '<p>Texto de ahora</p>');
        $old = $this->version('<p>Texto antiguo</p>');

        Livewire::withQueryParams([LegalPagesSettings::RESTORE_QUERY => $old->id])
            ->test(LegalPagesSettings::class)
            ->set('data.legal_privacy_content', '<p>Texto antiguo, corregido</p>')
            ->call('save');

        $this->assertSame('saved', LegalPageVersionModel::query()->where('page', self::PAGE)->orderByDesc('created_at')->orderByDesc('id')->first()?->reason);
    }

    public function test_an_unknown_version_to_restore_changes_nothing(): void
    {
        $settings = $this->app->make(SettingsServiceInterface::class);
        $settings->set('legal_privacy_content', '<p>Texto de ahora</p>');

        $page = Livewire::withQueryParams([LegalPagesSettings::RESTORE_QUERY => (string) Str::uuid()])
            ->test(LegalPagesSettings::class)
            ->assertSet('restoredVersion', '');
        $this->assertStringContainsString('Texto de ahora', $this->editorText($page->instance()));
    }

    public function test_covering_a_datum_asks_before_and_changes_the_version(): void
    {
        $this->newest();
        $version = $this->version('<p>Escriba a ana@ejemplo.org</p>');
        $this->version('<p>Otra vez ana@ejemplo.org</p>', 'aviso-legal');

        Livewire::test(LegalPageHistory::class)
            ->mountAction(TestAction::make('coverDatum')->table($version))
            ->fillForm(['datum' => 'ana@ejemplo.org'])
            ->assertMountedActionModalSee(['Aparece 1 vez en esta versión', 'Aparece también en 1 versión más'])
            ->callMountedAction()
            ->assertHasActionErrors(['confirmation']);

        $this->assertStringContainsString('ana@ejemplo.org', (string) $this->reload($version)->content);

        Livewire::test(LegalPageHistory::class)
            ->callAction(TestAction::make('coverDatum')->table($version), ['datum' => 'ana@ejemplo.org', 'confirmation' => true, 'everywhere' => false])
            ->assertHasNoActionErrors();

        $this->assertSame('<p>Escriba a [dato retirado]</p>', $this->reload($version)->content);
        $this->assertSame($this->admin->id, $this->reload($version)->redacted_by);
    }

    public function test_it_says_when_the_datum_is_not_there_and_changes_nothing(): void
    {
        $this->newest();
        $version = $this->version('<p>Texto</p>');

        Livewire::test(LegalPageHistory::class)
            ->mountAction(TestAction::make('coverDatum')->table($version))
            ->fillForm(['datum' => 'ana@ejemplo.org'])
            ->assertMountedActionModalSee('No aparece en esta versión. No se ha cambiado nada.')
            ->callMountedAction(['datum' => 'ana@ejemplo.org', 'confirmation' => true]);

        $this->assertNull($this->reload($version)->redacted_at);
    }

    public function test_covering_a_datum_is_for_the_administration_alone(): void
    {
        $version = $this->version('<p>Escriba a ana@ejemplo.org</p>');
        $this->actingAs($this->editorWithPermissions(['admin.access', 'pages.manage']));

        Livewire::test(LegalPageHistory::class)
            ->assertTableActionHidden('coverDatum', $version)
            ->assertTableActionVisible('viewVersion', $version);

        $this->assertStringContainsString('ana@ejemplo.org', (string) $this->reload($version)->content);
    }

    public function test_covering_a_datum_is_refused_while_impersonating(): void
    {
        $version = $this->version('<p>Escriba a ana@ejemplo.org</p>');
        $context = Mockery::mock(ImpersonationContextInterface::class);
        $context->shouldReceive('isActive')->andReturn(true);
        $context->shouldReceive('mode')->andReturn(ImpersonationMode::Simulate);
        $this->app->instance(ImpersonationContextInterface::class, $context);

        Livewire::test(LegalPageHistory::class)
            ->callAction(TestAction::make('coverDatum')->table($version), ['datum' => 'ana@ejemplo.org', 'confirmation' => true]);

        $this->assertStringContainsString('ana@ejemplo.org', (string) $this->reload($version)->content);
        $this->assertNull($this->reload($version)->redacted_at);
    }

    public function test_a_covered_version_says_so_and_warns_before_restoring(): void
    {
        $version = $this->version('<p>Escriba a [dato retirado]</p>');
        $version->forceFill(['redacted_at' => now(), 'redacted_by' => $this->admin->id])->save();

        Livewire::test(LegalPageHistory::class)
            ->assertSee('Dato retirado el')
            ->mountAction(TestAction::make('restoreVersion')->table($version))
            ->assertMountedActionModalSee('[dato retirado]');
    }

    private function editorText(mixed $page): string
    {
        $this->assertInstanceOf(LegalPagesSettings::class, $page);

        return (string) $page->form->getState()['legal_privacy_content'];
    }

    private function reload(LegalPageVersionModel $version): LegalPageVersionModel
    {
        return LegalPageVersionModel::query()->findOrFail($version->id);
    }
}
