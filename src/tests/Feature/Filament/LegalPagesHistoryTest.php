<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Legal\Services\LegalPageVersionsInterface;
use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Domain\Legal\Exceptions\LegalHistoryNotWritableException;
use App\Filament\Pages\Settings\LegalPagesSettings;
use App\Infrastructure\Persistence\Eloquent\Models\LegalPageVersionModel;
use App\Infrastructure\Persistence\Eloquent\Models\SettingModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use ArrayObject;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Mockery;
use RuntimeException;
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
        $versions->reviewCurrent('terminos-y-condiciones');
        $versions->reviewCurrent('aviso-legal');

        Livewire::test(LegalPagesSettings::class)
            ->fillForm(['legal_entity_name' => 'Después'])
            ->call('save');

        $rows = $this->rows('terminos-y-condiciones');
        $this->assertCount(2, $rows);
        $this->assertStringContainsString('Después', $rows[1]->rendered);
        $this->assertSame((string) $this->admin->id, $rows[1]->changed_by);
        $this->assertCount(1, $this->rows('aviso-legal'), 'A page that shows no datum has no new version');
    }

    public function test_a_text_that_was_not_edited_stays_as_it_was_stored_when_another_field_is_saved(): void
    {
        // Stored the way no editor writes it: it would come back wrapped and with its lines changed
        $this->settings()->set('legal_terms_content', "Texto plano\nsin párrafos <strong>y</strong> <a href=\"https://ejemplo.org\">enlace</a>");

        Livewire::test(LegalPagesSettings::class)
            ->fillForm(['legal_entity_phone' => '600000000'])
            ->call('save');

        $this->assertSame("Texto plano\nsin párrafos <strong>y</strong> <a href=\"https://ejemplo.org\">enlace</a>", $this->settings()->getStored('legal_terms_content'));
        $this->assertSame([], $this->rows('terminos-y-condiciones'));
    }

    public function test_the_edits_that_show_little_are_edits_and_are_saved_and_kept(): void
    {
        $this->settings()->set('legal_terms_content', '<p>Uno</p><p><strong>a</strong><a href="https://ejemplo.org">b</a></p>');
        $this->settings()->set('legal_notice_content', '<p>Uno</p><p>Dos</p>');

        Livewire::test(LegalPagesSettings::class)
            // A space between a bold word and a link, and a blank line
            ->set('data.legal_terms_content', '<p>Uno</p><p><strong>a</strong> <a href="https://ejemplo.org">b</a></p>')
            ->set('data.legal_notice_content', '<p>Uno</p><p></p><p>Dos</p>')
            ->call('save');

        $this->assertStringContainsString('</strong> <a', (string) $this->settings()->getStored('legal_terms_content'));
        $this->assertStringContainsString('<p></p>', (string) $this->settings()->getStored('legal_notice_content'));
        $this->assertCount(2, $this->rows('terminos-y-condiciones'), 'The first version of the page, then the space');
        $this->assertNotSame([], $this->rows('aviso-legal'));
    }

    public function test_saving_the_page_without_touching_a_text_keeps_no_version_of_it(): void
    {
        $this->settings()->set('legal_notice_content', '<p>Igual</p>');

        Livewire::test(LegalPagesSettings::class)
            ->fillForm(['legal_entity_phone' => '600000000'])
            ->call('save');

        $this->assertSame([], $this->rows('aviso-legal'));
    }

    /**
     * The state the editor gives back after opening a text: each list item with its inline content in a paragraph.
     *
     * @return array<string, mixed>
     */
    private function openedByTheBrowser(): array
    {
        $paragraph = static fn (string $text): array => ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]];

        return ['type' => 'doc', 'content' => [
            ['type' => 'bulletList', 'content' => [
                ['type' => 'listItem', 'content' => [$paragraph('uno')]],
                ['type' => 'listItem', 'content' => [$paragraph('dos'), ['type' => 'orderedList', 'content' => [
                    ['type' => 'listItem', 'content' => [$paragraph('anidado')]],
                ]]]],
                // Already a paragraph: the editor leaves it as the server gave it, with its alignment
                ['type' => 'listItem', 'content' => [['type' => 'paragraph', 'attrs' => ['textAlign' => 'start'], 'content' => [['type' => 'text', 'text' => 'con párrafo']]]]],
            ]],
        ]];
    }

    public function test_saving_only_a_phone_never_rewrites_a_list_the_editor_wrapped_in_paragraphs_on_opening(): void
    {
        $stored = '<ul><li>uno</li><li>dos<ol><li>anidado</li></ol></li><li><p>con párrafo</p></li></ul>';
        $this->settings()->set('legal_notice_content', $stored);

        Livewire::test(LegalPagesSettings::class)
            // What the browser sends back: the same text, every item wrapped
            ->set('data.legal_notice_content', $this->openedByTheBrowser())
            ->set('data.legal_entity_phone', '600000000')
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame($stored, $this->settings()->getStored('legal_notice_content'));
        $this->assertSame('600000000', $this->settings()->getStored('legal_entity_phone'));
        $this->assertSame([], $this->rows('aviso-legal'), 'No version of a text nobody touched, in nobody\'s name');
    }

    public function test_a_real_change_in_a_list_is_still_saved_and_kept(): void
    {
        $this->settings()->set('legal_notice_content', '<ul><li>uno</li></ul>');
        $edited = ['type' => 'doc', 'content' => [['type' => 'bulletList', 'content' => [
            ['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'uno cambiado']]]]],
        ]]]];

        Livewire::test(LegalPagesSettings::class)
            ->set('data.legal_notice_content', $edited)
            ->call('save');

        $this->assertStringContainsString('uno cambiado', (string) $this->settings()->getStored('legal_notice_content'));
        $this->assertSame(['before_history', 'saved'], array_map(static fn ($v): string => $v->reason, $this->rows('aviso-legal')));
    }

    /** The periods cannot be read now: a text that uses one of them cannot be checked */
    private function breakTheRetentionPeriods(): void
    {
        $this->app->bind(RetentionPolicyInterface::class, static function (): never {
            throw new RuntimeException('the periods cannot be read');
        });
    }

    public function test_a_text_that_uses_an_unreadable_datum_does_not_stop_saving_something_else(): void
    {
        $this->settings()->set('legal_privacy_content', '<p>Guardamos sus datos {{plazo_baja}}</p>');
        $this->settings()->set('legal_privacy_published', '1');
        $this->settings()->set('legal_notice_content', '<p>Aviso</p>');
        $this->breakTheRetentionPeriods();

        Livewire::test(LegalPagesSettings::class)
            ->set('data.legal_entity_phone', '600000000')
            ->set('data.legal_notice_content', '<p>Aviso cambiado</p>')
            ->call('save')
            ->assertNotNotified(__('filament.pages.legal.history.unreadable_title'));

        $this->assertSame('600000000', $this->settings()->getStored('legal_entity_phone'));
        $this->assertSame([], $this->rows('politica-de-privacidad'), 'Nothing is kept for a page nobody changed and that cannot be read');
        $this->assertSame(['before_history', 'saved'], array_map(static fn ($v): string => $v->reason, $this->rows('aviso-legal')));
    }

    public function test_changing_a_text_that_still_uses_an_unreadable_datum_stops_the_save_and_keeps_the_form(): void
    {
        $this->settings()->set('legal_privacy_content', '<p>Guardamos sus datos {{plazo_baja}}</p>');
        $this->settings()->set('legal_privacy_published', '1');
        $this->breakTheRetentionPeriods();

        $page = Livewire::test(LegalPagesSettings::class)
            ->set('data.legal_privacy_content', '<p>Guardamos sus datos {{plazo_baja}} y más</p>')
            ->set('data.legal_notice_content', '<p>Otro aviso</p>')
            ->call('save')
            // It names the page, says a datum cannot be read, where to look and that the form keeps what was written
            ->assertNotified(Notification::make()
                ->title(__('filament.pages.legal.history.unreadable_title'))
                ->body(__('filament.pages.legal.history.unreadable_body', ['pages' => '"'.__('legal.privacy_policy').'"']))
                ->danger()
                ->persistent());

        $this->assertStringContainsString('Otro aviso', (string) json_encode($page->get('data.legal_notice_content')));
        $this->assertStringContainsString('Privacidad y Módulos', __('filament.pages.legal.history.unreadable_body'));

        $this->assertSame('<p>Guardamos sus datos {{plazo_baja}}</p>', $this->settings()->getStored('legal_privacy_content'));
        $this->assertNull($this->settings()->getStored('legal_notice_content'), 'Nothing is saved, not even what could be');
        $this->assertSame(0, LegalPageVersionModel::query()->count());
    }

    public function test_a_text_that_no_longer_uses_the_unreadable_datum_is_saved_with_no_made_up_sentence(): void
    {
        $this->settings()->set('legal_privacy_content', '<p>Guardamos sus datos {{plazo_baja}}</p>');
        $this->settings()->set('legal_privacy_published', '1');
        $this->breakTheRetentionPeriods();

        Livewire::test(LegalPagesSettings::class)
            ->set('data.legal_privacy_content', '<p>Guardamos sus datos el tiempo necesario</p>')
            ->call('save')
            ->assertNotNotified(__('filament.pages.legal.history.unreadable_title'));

        $this->assertSame('<p>Guardamos sus datos el tiempo necesario</p>', $this->settings()->getStored('legal_privacy_content'));

        $rows = $this->rows('politica-de-privacidad');

        $this->assertSame(['saved'], array_map(static fn ($v): string => $v->reason, $rows), 'What the page showed before cannot be known, so it is not kept as a baseline');

        foreach ($rows as $row) {
            $this->assertStringNotContainsString('no se puede', $row->rendered);
            $this->assertStringNotContainsString('{{', $row->rendered);
        }
    }

    public function test_unpublishing_a_page_that_uses_an_unreadable_datum_always_works_and_keeps_no_made_up_version(): void
    {
        $this->settings()->set('legal_privacy_content', '<p>Guardamos sus datos {{plazo_baja}}</p>');
        $this->settings()->set('legal_privacy_published', '1');
        $this->breakTheRetentionPeriods();

        Livewire::test(LegalPagesSettings::class)
            ->set('data.legal_privacy_published', false)
            ->call('save')
            ->assertNotNotified(__('filament.pages.legal.history.unreadable_title'));

        $this->assertContains((string) $this->settings()->getStored('legal_privacy_published'), ['', '0']);
        $this->assertSame([], $this->rows('politica-de-privacidad'));
    }

    public function test_publishing_a_page_that_uses_an_unreadable_datum_is_stopped(): void
    {
        $this->settings()->set('legal_privacy_content', '<p>Guardamos sus datos {{plazo_baja}}</p>');
        $this->settings()->set('legal_privacy_published', '0');
        $this->breakTheRetentionPeriods();

        Livewire::test(LegalPagesSettings::class)
            ->set('data.legal_privacy_published', true)
            ->call('save')
            ->assertNotified(__('filament.pages.legal.history.unreadable_title'));

        $this->assertSame('0', $this->settings()->getStored('legal_privacy_published'));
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

    public function test_a_refused_save_leaves_no_rows_behind_on_a_site_with_no_texts(): void
    {
        $page = Livewire::test(LegalPagesSettings::class);

        // Another person saves one text while this page is open
        $this->settings()->set('legal_notice_content', '<p>De la otra persona</p>');

        $page->fillForm(['legal_entity_phone' => '600000000'])
            ->call('save')
            ->assertNotified(__('filament.pages.legal.history.stale_title'));

        // The rows the save creates to lock them are undone with it, or the seeder would find them and skip them
        $this->assertFalse(SettingModel::query()->where('key', 'legal_privacy_content')->exists());
        $this->assertFalse(SettingModel::query()->where('key', 'legal_terms_published')->exists());
        $this->assertNull($this->settings()->getStored('legal_entity_phone'));
    }

    public function test_a_label_that_fails_with_an_sql_error_does_not_break_the_save(): void
    {
        $this->settings()->set('legal_privacy_content', '<p>Guardamos sus datos {{plazo_baja}}</p>');
        $this->settings()->set('legal_privacy_published', '1');
        // The label reads something that is not there: on PostgreSQL that aborts the transaction it runs in. Only while
        // saving, so drawing the page is not what breaks
        $saving = new ArrayObject(['now' => false]);
        $original = $this->app->make(RetentionPolicyInterface::class);
        $this->app->bind(RetentionPolicyInterface::class, static function () use ($saving, $original): RetentionPolicyInterface {
            if ($saving['now']) {
                // Once: what runs after the save (the search index, in tests) is not what is being checked
                $saving['now'] = false;
                DB::select('select * from a_table_that_does_not_exist');
            }

            return $original;
        });

        $page = Livewire::test(LegalPagesSettings::class)
            ->set('data.legal_entity_phone', '600000000')
            ->set('data.legal_notice_content', '<p>Aviso cambiado</p>');
        $saving['now'] = true;
        $page->call('save')
            ->assertNotNotified(__('filament.pages.legal.history.unreadable_title'))
            ->assertNotNotified(__('filament.pages.legal.history.not_saved_title'));

        $this->assertSame('600000000', $this->settings()->getStored('legal_entity_phone'));
        $this->assertSame('<p>Aviso cambiado</p>', $this->settings()->getStored('legal_notice_content'));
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
