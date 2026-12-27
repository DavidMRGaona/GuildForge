<?php

declare(strict_types=1);

namespace Tests\Feature\Legal;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Legal\DTOs\LegalPageSnapshotDTO;
use App\Application\Legal\Services\LegalPageVersionsInterface;
use App\Application\Legal\Services\LegalTextRendererInterface;
use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Application\Services\LegalPageServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Legal\Enums\LegalTextKind;
use App\Domain\Legal\Enums\LegalVersionReason;
use App\Domain\Legal\Exceptions\LegalHistoryNotWritableException;
use App\Infrastructure\Legal\Templates\CookiePolicyTemplate;
use App\Infrastructure\Legal\Templates\LegalNoticeTemplate;
use App\Infrastructure\Legal\Templates\TermsTemplate;
use App\Infrastructure\Persistence\Eloquent\Models\LegalPageVersionModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Services\LegalPageService;
use ArrayObject;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Mockery;
use RuntimeException;
use Tests\Support\Legal\ReviewedPrivacyPolicy;
use Tests\TestCase;

final class LegalPageVersionsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string PAGE = 'politica-de-privacidad';

    private function versions(): LegalPageVersionsInterface
    {
        return $this->app->make(LegalPageVersionsInterface::class);
    }

    private function settings(): SettingsServiceInterface
    {
        return $this->app->make(SettingsServiceInterface::class);
    }

    /**
     * @return list<LegalPageVersionModel> oldest first
     */
    private function rows(string $page = self::PAGE): array
    {
        return array_values(LegalPageVersionModel::query()->where('page', $page)->orderBy('created_at')->orderBy('id')->get()->all());
    }

    private function snapshot(string $content, bool $published = false): LegalPageSnapshotDTO
    {
        return new LegalPageSnapshotDTO($content, $published);
    }

    public function test_a_change_keeps_a_version_with_who_and_how_the_page_showed_it(): void
    {
        $this->settings()->set('legal_entity_name', 'Asociación Dados');
        $actor = UserModel::factory()->admin()->create();

        $written = $this->versions()->recordChange(self::PAGE, $this->snapshot(''), $this->snapshot('<p>Somos {{nombre}}</p><script>alert(1)</script>', true), (string) $actor->id);

        $this->assertTrue($written);
        [$version] = $this->rows();
        $this->assertSame('<p>Somos {{nombre}}</p><script>alert(1)</script>', $version->content);
        $this->assertStringContainsString('Somos Asociación Dados', $version->rendered);
        $this->assertStringNotContainsString('<script>', $version->rendered);
        $this->assertSame((string) $actor->id, $version->changed_by);
        $this->assertSame(LegalVersionReason::Saved->value, $version->reason);
        $this->assertSame(LegalTextKind::Own->value, $version->kind);
        $this->assertTrue($version->published);
        $this->assertNull($version->redacted_at);
    }

    public function test_saving_without_changes_keeps_nothing_and_the_way_the_blocks_are_laid_out_is_no_change(): void
    {
        $this->assertFalse($this->versions()->recordChange(self::PAGE, $this->snapshot("<p>a</p>\r\n<p>b</p>", false), $this->snapshot("<p>a</p>\n  <p>b</p>\n", false), null));
        $this->assertFalse($this->versions()->recordChange(self::PAGE, $this->snapshot('<p>a</p> <p>b</p>', true), $this->snapshot("<p>a</p>\n<p>b</p>", true), null));
        $this->assertSame(0, LegalPageVersionModel::query()->count());
    }

    public function test_the_text_from_before_the_history_is_the_first_version_once_with_the_page_as_it_was_shown(): void
    {
        $this->settings()->set('legal_entity_name', 'Nombre nuevo');
        // Worked out before the save wrote anything: the old name, as the page showed it then
        $before = new LegalPageSnapshotDTO('<p>Somos {{nombre}}</p>', true, '<p>Somos Nombre antiguo</p>');

        $this->versions()->recordChange(self::PAGE, $before, $this->snapshot('<p>Somos {{nombre}} y más</p>', true), null);
        $this->versions()->recordChange(self::PAGE, $this->snapshot('<p>Somos {{nombre}} y más</p>', true), $this->snapshot('<p>Otro</p>', true), null);

        $rows = $this->rows();
        $this->assertSame(['before_history', 'saved', 'saved'], array_map(static fn ($v): string => $v->reason, $rows));
        $this->assertStringContainsString('Nombre antiguo', $rows[0]->rendered);
        $this->assertStringNotContainsString('Nombre nuevo', $rows[0]->rendered);
        $this->assertTrue($rows[0]->published, 'The text from before keeps whether it was published');
        $this->assertNull($rows[0]->changed_by, 'It names nobody');
    }

    public function test_a_save_that_changes_nothing_of_the_text_but_the_switch_keeps_a_version(): void
    {
        $this->versions()->recordChange(self::PAGE, $this->snapshot('', false), $this->snapshot('<p>Texto</p>', false), null);
        $this->assertFalse($this->versions()->recordChange(self::PAGE, $this->snapshot('<p>Texto</p>', false), $this->snapshot('<p>Texto</p>', false), null));

        $this->assertTrue($this->versions()->recordChange(self::PAGE, $this->snapshot('<p>Texto</p>', false), $this->snapshot('<p>Texto</p>', true), null));

        $published = array_map(static fn ($v): bool => $v->published, $this->rows());
        $this->assertSame([false, true], $published);
    }

    public function test_a_change_of_the_data_of_the_association_the_page_shows_keeps_a_version(): void
    {
        $this->settings()->set('legal_entity_name', 'Primera');
        $this->versions()->recordChange(self::PAGE, $this->snapshot(''), $this->snapshot('<p>{{nombre}}</p>', true), null);
        $this->settings()->set('legal_entity_name', 'Segunda');

        $written = $this->versions()->recordChange(self::PAGE, $this->snapshot('<p>{{nombre}}</p>', true), $this->snapshot('<p>{{nombre}}</p>', true), null);

        $this->assertTrue($written);
        $rows = $this->rows();
        $this->assertCount(2, $rows);
        $this->assertStringContainsString('Segunda', $rows[1]->rendered);
        $this->assertSame($rows[1]->content, $rows[0]->content);
    }

    public function test_an_empty_text_before_has_no_first_version_and_two_empty_texts_are_no_change(): void
    {
        $this->assertFalse($this->versions()->recordChange(self::PAGE, $this->snapshot('  ', false), $this->snapshot('<p></p>', true), null));

        $this->versions()->recordChange(self::PAGE, $this->snapshot('  ', false), $this->snapshot('<p>Nuevo</p>', false), null);

        $this->assertCount(1, $this->rows());
    }

    public function test_pages_keep_their_own_history_and_the_restoring_reason_is_kept(): void
    {
        $this->versions()->recordChange(self::PAGE, $this->snapshot(''), $this->snapshot('<p>Uno</p>'), null, LegalVersionReason::Restored);
        $this->versions()->recordChange('aviso-legal', $this->snapshot(''), $this->snapshot('<p>Dos</p>'), null);

        $this->assertCount(1, $this->rows(self::PAGE));
        $this->assertCount(1, $this->rows('aviso-legal'));
        $this->assertSame('restored', $this->rows(self::PAGE)[0]->reason);
    }

    public function test_the_list_of_versions_never_carries_the_texts(): void
    {
        $this->versions()->recordChange(self::PAGE, $this->snapshot(''), $this->snapshot('<p>Un texto largo</p>'), null);

        $list = $this->versions()->forPage(self::PAGE);

        $this->assertCount(1, $list);
        $this->assertSame(
            ['id', 'page', 'kind', 'reason', 'published', 'changedBy', 'createdAt', 'redactedAt'],
            array_keys(get_object_vars($list[0])),
        );
        $this->assertSame(LegalVersionReason::Saved, $list[0]->reason);
    }

    private function store(string $content, bool $published, string $slug = self::PAGE): void
    {
        $prefix = LegalPageService::LEGAL_PAGES[$slug]['prefix'];
        $this->settings()->set($prefix.'content', $content);
        $this->settings()->set($prefix.'published', $published ? '1' : '0');
    }

    public function test_the_daily_review_keeps_the_text_of_a_page_with_no_history_and_then_only_what_changed_by_itself(): void
    {
        $this->settings()->set('legal_entity_name', 'Primera');
        $this->store('<p>{{nombre}}</p>', true);

        $this->assertTrue($this->versions()->reviewCurrent(self::PAGE));
        $this->assertFalse($this->versions()->reviewCurrent(self::PAGE), 'Nothing changed');

        $this->settings()->set('legal_entity_name', 'Segunda');
        $this->assertTrue($this->versions()->reviewCurrent(self::PAGE));
        $this->assertFalse($this->versions()->reviewCurrent(self::PAGE));

        $rows = $this->rows();
        $this->assertSame(['before_history', 'reviewed'], array_map(static fn ($v): string => $v->reason, $rows));
        $this->assertSame([null, null], array_map(static fn ($v): ?string => $v->changed_by, $rows));
        $this->assertStringContainsString('Segunda', $rows[1]->rendered);
        $this->assertTrue($rows[1]->published);
    }

    public function test_the_daily_review_reads_what_is_stored_now_and_never_a_snapshot_taken_before(): void
    {
        $this->store('<p>Viejo</p>', true);
        $this->versions()->reviewCurrent(self::PAGE);
        $this->store('<p>Nuevo</p>', true);
        $this->versions()->recordChange(self::PAGE, $this->snapshot('<p>Viejo</p>', true), $this->snapshot('<p>Nuevo</p>', true), '0197a000-0000-7000-8000-000000000001');

        // A review that read the page before the save would write old, new, old
        $this->assertFalse($this->versions()->reviewCurrent(self::PAGE));
        $this->assertSame(['before_history', 'saved'], array_map(static fn ($v): string => $v->reason, $this->rows()));
    }

    public function test_the_review_writes_nothing_when_a_label_cannot_be_read_and_the_next_night_it_does(): void
    {
        $this->store('<p>Guardamos sus datos {{plazo_baja}}</p>', true);
        $this->versions()->reviewCurrent(self::PAGE);
        $this->store('<p>Guardamos sus datos {{plazo_baja}}</p><p>Más</p>', true);

        $original = $this->app->make(RetentionPolicyInterface::class);
        $state = new ArrayObject(['broken' => true]);
        $this->app->bind(RetentionPolicyInterface::class, static function () use ($state, $original): RetentionPolicyInterface {
            if ($state['broken']) {
                throw new RuntimeException('the periods cannot be read');
            }

            return $original;
        });

        try {
            $this->versions()->reviewCurrent(self::PAGE);
            $this->fail('It should refuse');
        } catch (LegalHistoryNotWritableException $exception) {
            $this->assertSame('unreadable', $exception->reason);
        }

        $this->assertCount(1, $this->rows(), 'The sentence that stands in for the label is never kept as the text');

        $state['broken'] = false;
        $this->assertTrue($this->versions()->reviewCurrent(self::PAGE));
        $this->assertStringNotContainsString('no se puede', $this->rows()[1]->rendered);
    }

    public function test_a_change_with_nothing_known_about_the_page_before_keeps_only_the_save_and_only_when_it_differs(): void
    {
        $editor = '0197a000-0000-7000-8000-000000000001';

        // No history and nothing known about the text it had: only the save, never a baseline
        $this->assertTrue($this->versions()->recordChange(self::PAGE, null, $this->snapshot('<p>Uno</p>', true), $editor));
        $this->assertSame(['saved'], array_map(static fn ($v): string => $v->reason, $this->rows()));

        // The same text again keeps nothing, another one keeps it, and no review of the unknown is made up
        $this->assertFalse($this->versions()->recordChange(self::PAGE, null, $this->snapshot('<p>Uno</p>', true), $editor));
        $this->assertTrue($this->versions()->recordChange(self::PAGE, null, $this->snapshot('<p>Dos</p>', true), $editor));
        $this->assertSame(['saved', 'saved'], array_map(static fn ($v): string => $v->reason, $this->rows()));

        // A page that is blank before and after keeps nothing
        $this->assertFalse($this->versions()->recordChange('aviso-legal', null, $this->snapshot('', false), $editor));
    }

    public function test_a_save_is_refused_when_a_label_of_the_page_cannot_be_read_and_keeps_nothing(): void
    {
        $this->app->bind(RetentionPolicyInterface::class, static function (): never {
            throw new RuntimeException('the periods cannot be read');
        });

        $this->expectException(LegalHistoryNotWritableException::class);

        try {
            $this->versions()->recordChange(self::PAGE, $this->snapshot('', false), $this->snapshot('<p>{{plazo_baja}}</p>', true), null);
        } finally {
            $this->assertSame(0, LegalPageVersionModel::query()->count());
        }
    }

    public function test_a_page_that_changed_by_itself_before_a_save_keeps_that_in_nobodys_name_first(): void
    {
        $this->settings()->set('legal_entity_name', 'Primera');
        $text = '<p>Somos {{nombre}}</p>';
        $editor = '0197a000-0000-7000-8000-000000000001';
        $this->versions()->recordChange(self::PAGE, $this->snapshot(''), $this->snapshot($text, true), $editor);

        // The name changes in another place, and somebody saves another field: the text is the same
        $this->settings()->set('legal_entity_name', 'Segunda');
        $this->assertTrue($this->versions()->recordChange(self::PAGE, $this->snapshot($text, true), $this->snapshot($text, true), $editor));

        $this->assertSame(['saved', 'reviewed'], array_map(static fn ($v): string => $v->reason, $this->rows()));
        $this->assertSame([$editor, null], array_map(static fn ($v): ?string => $v->changed_by, $this->rows()));
        $this->assertStringContainsString('Segunda', $this->rows()[1]->rendered);

        // The page changes by itself again and the save changes the text: what changed by itself, then the save
        $this->settings()->set('legal_entity_name', 'Tercera');
        $this->assertTrue($this->versions()->recordChange(self::PAGE, $this->snapshot($text, true), $this->snapshot('<p>Otro texto</p>', true), $editor));

        $rows = $this->rows();
        $this->assertSame(['saved', 'reviewed', 'reviewed', 'saved'], array_map(static fn ($v): string => $v->reason, $rows));
        $this->assertSame([$editor, null, null, $editor], array_map(static fn ($v): ?string => $v->changed_by, $rows));
        $this->assertStringContainsString('Tercera', $rows[2]->rendered);
        $this->assertStringContainsString('Otro texto', $rows[3]->rendered);

        // Nothing happened by itself and nothing is saved: nothing is kept
        $this->assertFalse($this->versions()->recordChange(self::PAGE, $this->snapshot('<p>Otro texto</p>', true), $this->snapshot('<p>Otro texto</p>', true), $editor));
        $this->assertCount(4, $this->rows());
    }

    public function test_the_fingerprint_is_keyed_with_the_key_of_the_site_so_a_guessed_text_cannot_be_checked_against_it(): void
    {
        $this->versions()->recordChange(self::PAGE, $this->snapshot(''), $this->snapshot('<p>Texto</p>', true), null);
        $stored = $this->rows()[0]->fingerprint;

        $this->assertSame(64, strlen($stored));
        $this->assertNotSame(hash('sha256', "<p>Texto</p>\n1"), $stored);
        $this->assertSame(hash_hmac('sha256', "<p>Texto</p>\n1", 'legal-text-fingerprint|'.config('app.key')), $stored);
    }

    public function test_turning_the_key_keeps_one_version_without_author_at_the_next_review_and_then_nothing(): void
    {
        $current = $this->snapshot('<p>Texto</p>', true);
        $this->store('<p>Texto</p>', true);
        $this->versions()->recordChange(self::PAGE, $this->snapshot(''), $current, '0197a000-0000-7000-8000-000000000001');

        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);

        $this->assertTrue($this->versions()->reviewCurrent(self::PAGE));
        $this->assertFalse($this->versions()->reviewCurrent(self::PAGE));
        $this->assertSame(['saved', 'reviewed'], array_map(static fn ($v): string => $v->reason, $this->rows()));
    }

    public function test_without_a_key_nothing_is_written_and_it_says_so(): void
    {
        config(['app.key' => '']);

        $this->expectException(LegalHistoryNotWritableException::class);

        try {
            $this->versions()->recordChange(self::PAGE, $this->snapshot(''), $this->snapshot('<p>Texto</p>'), null);
        } finally {
            $this->assertSame(0, LegalPageVersionModel::query()->count());
        }
    }

    public function test_the_daily_review_ignores_an_empty_page(): void
    {
        $this->assertFalse($this->versions()->reviewCurrent(self::PAGE));
        $this->assertSame(0, LegalPageVersionModel::query()->count());
    }

    public function test_it_refuses_while_impersonating_in_any_mode(): void
    {
        $context = Mockery::mock(ImpersonationContextInterface::class);
        $context->shouldReceive('isActive')->andReturn(true);
        $this->app->instance(ImpersonationContextInterface::class, $context);

        try {
            $this->versions()->recordChange(self::PAGE, $this->snapshot(''), $this->snapshot('<p>x</p>'), null);
            $this->fail('It should refuse');
        } catch (LegalHistoryNotWritableException $exception) {
            $this->assertTrue($exception->isImpersonation());
        }

        $this->assertSame(0, LegalPageVersionModel::query()->count());
    }

    public function test_when_the_version_cannot_be_written_it_throws_and_leaves_nothing(): void
    {
        // The table that points to it goes first, or PostgreSQL refuses
        Schema::drop('legal_page_version_coverings');
        Schema::drop('legal_page_versions');

        $this->expectException(LegalHistoryNotWritableException::class);

        $this->versions()->recordChange(self::PAGE, $this->snapshot(''), $this->snapshot('<p>x</p>'), null);
    }

    public function test_the_text_a_version_keeps_as_shown_is_what_the_page_shows_for_the_four_templates(): void
    {
        $settings = $this->settings();
        $settings->set('legal_entity_name', 'Asociación Dados');
        $settings->set('legal_entity_email', 'hola@example.test');
        $templates = [
            'politica-de-privacidad' => ReviewedPrivacyPolicy::content(),
            'aviso-legal' => LegalNoticeTemplate::content(),
            'politica-de-cookies' => CookiePolicyTemplate::content(),
            'terminos-y-condiciones' => TermsTemplate::content(),
        ];
        $pages = $this->app->make(LegalPageServiceInterface::class);

        foreach ($templates as $slug => $content) {
            $prefix = LegalPageService::LEGAL_PAGES[$slug]['prefix'];
            $settings->set($prefix.'content', $content);
            $settings->set($prefix.'published', '1');

            $this->assertSame($pages->getPublishedPage($slug)?->content, $this->app->make(LegalTextRendererInterface::class)->render($content), $slug);
        }
    }

    public function test_a_replaced_text_is_kept_once_and_never_while_impersonating(): void
    {
        $text = $this->snapshot('<p>Borrador</p>');
        $context = Mockery::mock(ImpersonationContextInterface::class);
        $context->shouldReceive('isActive')->andReturn(true, false);
        $this->app->instance(ImpersonationContextInterface::class, $context);

        try {
            $this->versions()->keepReplaced(self::PAGE, $text, null);
            $this->fail('It was kept');
        } catch (LegalHistoryNotWritableException $exception) {
            $this->assertTrue($exception->isImpersonation());
            $this->assertSame(0, LegalPageVersionModel::query()->count());
        }

        $this->assertTrue($this->versions()->keepReplaced(self::PAGE, $text, null));
        $this->assertFalse($this->versions()->keepReplaced(self::PAGE, $text, null));
        $this->assertFalse($this->versions()->keepReplaced(self::PAGE, $this->snapshot('<p></p>'), null));
        $this->assertSame(['replaced'], LegalPageVersionModel::query()->pluck('reason')->all());
    }
}
