<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Legal\DTOs\LegalPageSnapshotDTO;
use App\Application\Legal\Services\LegalPageVersionsInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Domain\Legal\Exceptions\LegalHistoryNotWritableException;
use App\Filament\Pages\Settings\LegalPagesSettings;
use App\Infrastructure\Persistence\Eloquent\Models\LegalPageVersionModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

final class LegalPagesHistoryTest extends TestCase
{
    use LazilyRefreshDatabase;

    private UserModel $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = UserModel::factory()->admin()->create();
        $this->actingAs($this->admin);
    }

    private function settings(): SettingsServiceInterface
    {
        return $this->app->make(SettingsServiceInterface::class);
    }

    /**
     * @return list<LegalPageVersionModel> oldest first
     */
    private function rows(string $page): array
    {
        return array_values(LegalPageVersionModel::query()->where('page', $page)->orderBy('created_at')->orderBy('id')->get()->all());
    }

    public function test_saving_a_new_text_keeps_a_version_with_the_account_that_saved_it_and_that_it_was_published(): void
    {
        Livewire::test(LegalPagesSettings::class)
            ->fillForm(['legal_notice_published' => true, 'legal_notice_content' => '<p>Aviso nuevo</p>'])
            ->call('save')
            ->assertHasNoFormErrors();

        $rows = $this->rows('aviso-legal');

        $this->assertCount(1, $rows);
        $this->assertSame('<p>Aviso nuevo</p>', $rows[0]->content);
        $this->assertSame((string) $this->admin->id, $rows[0]->changed_by);
        $this->assertTrue($rows[0]->published);
        $this->assertSame('1', $this->settings()->getStored('legal_notice_published'));
    }

    public function test_the_text_there_was_before_the_history_is_kept_as_it_was_shown_even_when_the_data_change_in_the_same_save(): void
    {
        $this->settings()->set('legal_entity_name', 'Nombre antiguo');
        $this->settings()->set('legal_cookies_content', '<p>Somos {{nombre}}</p>');
        $this->settings()->set('legal_cookies_published', '1');

        Livewire::test(LegalPagesSettings::class)
            ->fillForm(['legal_entity_name' => 'Nombre nuevo', 'legal_cookies_content' => '<p>Somos {{nombre}} hoy</p>'])
            ->call('save');

        $rows = $this->rows('politica-de-cookies');

        $this->assertSame(['before_history', 'saved'], array_map(static fn ($v): string => $v->reason, $rows));
        $this->assertSame('<p>Somos {{nombre}}</p>', $rows[0]->content);
        $this->assertStringContainsString('Nombre antiguo', $rows[0]->rendered);
        $this->assertStringNotContainsString('Nombre nuevo', $rows[0]->rendered);
        $this->assertTrue($rows[0]->published, 'The first version keeps whether the page was published');
        $this->assertStringContainsString('Nombre nuevo', $rows[1]->rendered);
        $this->assertTrue($rows[1]->published);
    }

    public function test_changing_the_data_the_page_shows_keeps_a_version_in_the_name_of_who_saved(): void
    {
        $this->settings()->set('legal_terms_content', '<p>{{nombre}}</p>');
        $this->settings()->set('legal_entity_name', 'Antes');
        $this->settings()->set('legal_notice_content', '<p>Sin ningún dato</p>');
        $versions = $this->app->make(LegalPageVersionsInterface::class);
        $versions->reviewCurrent('terminos-y-condiciones', new LegalPageSnapshotDTO('<p>{{nombre}}</p>', false));
        $versions->reviewCurrent('aviso-legal', new LegalPageSnapshotDTO('<p>Sin ningún dato</p>', false));

        Livewire::test(LegalPagesSettings::class)
            ->fillForm(['legal_entity_name' => 'Después'])
            ->call('save');

        $rows = $this->rows('terminos-y-condiciones');
        $this->assertCount(2, $rows);
        $this->assertStringContainsString('Después', $rows[1]->rendered);
        $this->assertSame((string) $this->admin->id, $rows[1]->changed_by);
        $this->assertCount(1, $this->rows('aviso-legal'), 'A page that shows no datum has no new version');
    }

    public function test_a_text_the_editor_wrote_again_is_not_rewritten_nor_versioned_when_another_field_is_saved(): void
    {
        $this->settings()->set('legal_terms_content', "<p>Igual</p>\n<p></p>");

        Livewire::test(LegalPagesSettings::class)
            ->fillForm(['legal_terms_content' => '<p>Igual</p>', 'legal_entity_phone' => '600000000'])
            ->call('save');

        $this->assertSame("<p>Igual</p>\n<p></p>", $this->settings()->getStored('legal_terms_content'));
        $this->assertSame([], $this->rows('terminos-y-condiciones'));
    }

    public function test_saving_the_page_without_touching_a_text_keeps_no_version_of_it(): void
    {
        $this->settings()->set('legal_notice_content', '<p>Igual</p>');

        Livewire::test(LegalPagesSettings::class)
            ->fillForm(['legal_entity_phone' => '600000000'])
            ->call('save');

        $this->assertSame([], $this->rows('aviso-legal'));
    }

    public function test_the_text_is_not_saved_when_its_version_cannot_be_written(): void
    {
        $this->settings()->set('legal_notice_content', '<p>Antes</p>');
        $versions = Mockery::mock(LegalPageVersionsInterface::class);
        $versions->shouldReceive('recordChange')->andThrow(LegalHistoryNotWritableException::unavailable());
        $this->app->instance(LegalPageVersionsInterface::class, $versions);

        Livewire::test(LegalPagesSettings::class)
            ->fillForm(['legal_notice_content' => '<p>Despues</p>', 'legal_entity_name' => 'Cambiado'])
            ->call('save')
            ->assertNotified(__('filament.pages.legal.history.not_saved_title'));

        $this->assertSame('<p>Antes</p>', $this->settings()->getStored('legal_notice_content'));
        $this->assertNotSame('Cambiado', $this->settings()->getStored('legal_entity_name'));
    }

    public function test_while_impersonating_it_says_so_and_does_not_ask_to_warn_whoever_runs_the_site(): void
    {
        $context = Mockery::mock(ImpersonationContextInterface::class);
        $context->shouldReceive('isActive')->andReturn(true);
        $context->shouldReceive('mode')->andReturn(ImpersonationMode::Simulate);
        $this->app->instance(ImpersonationContextInterface::class, $context);

        Livewire::test(LegalPagesSettings::class)
            ->fillForm(['legal_notice_content' => '<p>Nuevo</p>'])
            ->call('save')
            ->assertNotified(__('filament.pages.legal.history.impersonating_title'));

        $this->assertNull($this->settings()->getStored('legal_notice_content'));
    }

    public function test_a_page_opened_before_another_save_does_not_undo_it(): void
    {
        $this->settings()->set('legal_notice_content', '<p>Uno</p>');
        $page = Livewire::test(LegalPagesSettings::class);

        // Another person saves a new text while this page is open
        $this->settings()->set('legal_notice_content', '<p>De la otra persona</p>');

        $page->fillForm(['legal_entity_phone' => '600000000'])
            ->call('save')
            ->assertNotified(__('filament.pages.legal.history.stale_title'));

        $this->assertSame('<p>De la otra persona</p>', $this->settings()->getStored('legal_notice_content'));
        $this->assertNull($this->settings()->getStored('legal_entity_phone'));
        $this->assertSame([], $this->rows('aviso-legal'));
    }

    public function test_saving_twice_from_the_same_page_works(): void
    {
        $page = Livewire::test(LegalPagesSettings::class)
            ->fillForm(['legal_notice_content' => '<p>Uno</p>'])
            ->call('save');
        $page->fillForm(['legal_notice_content' => '<p>Dos</p>'])->call('save');

        $this->assertSame(['<p>Uno</p>', '<p>Dos</p>'], array_map(static fn ($v): string => $v->content, $this->rows('aviso-legal')));
    }
}
