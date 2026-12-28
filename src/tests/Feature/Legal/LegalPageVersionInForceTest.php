<?php

declare(strict_types=1);

namespace Tests\Feature\Legal;

use App\Application\Legal\DTOs\LegalPageSnapshotDTO;
use App\Application\Legal\DTOs\LegalPageVersionDTO;
use App\Application\Legal\Services\LegalPageVersionsInterface;
use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Legal\Enums\LegalVersionReason;
use App\Domain\Legal\Exceptions\LegalHistoryNotWritableException;
use App\Infrastructure\Legal\Templates\TermsTemplate;
use App\Infrastructure\Persistence\Eloquent\Models\LegalPageVersionModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\Privacy\FakeRetentionPolicy;
use Tests\TestCase;

/**
 * Which version of a legal page is the one people read now (core#1308): whoever accepts the terms accepts that one.
 */
final class LegalPageVersionInForceTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string PAGE = 'terminos-y-condiciones';

    public function test_it_is_the_last_version_when_the_page_still_shows_it(): void
    {
        $this->publish('<p>Condiciones</p>');
        $this->versions()->recordChange(self::PAGE, new LegalPageSnapshotDTO('', false), new LegalPageSnapshotDTO('<p>Condiciones</p>', true), null);

        $version = $this->versions()->versionInForce(self::PAGE);

        $this->assertInstanceOf(LegalPageVersionDTO::class, $version);
        $this->assertSame(LegalPageVersionModel::query()->sole()->id, $version->id);
        $this->assertTrue($version->published);
    }

    public function test_a_text_with_no_version_yet_gets_its_first_one_with_no_author(): void
    {
        $this->publish('<p>Condiciones</p>');

        $version = $this->versions()->versionInForce(self::PAGE);

        $row = LegalPageVersionModel::query()->sole();
        $this->assertSame($row->id, $version?->id);
        $this->assertSame(LegalVersionReason::BeforeHistory->value, $row->reason);
        $this->assertNull($row->changed_by);
        $this->assertSame($row->id, $this->versions()->versionInForce(self::PAGE)?->id, 'Asking again keeps no other');
        $this->assertSame(1, LegalPageVersionModel::query()->count());
    }

    public function test_a_page_that_changed_by_itself_since_its_last_version_gets_another(): void
    {
        $this->settings()->set('legal_entity_name', 'Primera');
        $this->publish('<p>Condiciones de {{nombre}}</p>');
        $first = $this->versions()->versionInForce(self::PAGE);
        $this->settings()->set('legal_entity_name', 'Segunda');

        $second = $this->versions()->versionInForce(self::PAGE);

        $this->assertNotSame($first?->id, $second?->id);
        $this->assertSame(LegalVersionReason::Reviewed, $second?->reason);
        $this->assertStringContainsString('Segunda', (string) LegalPageVersionModel::query()->find($second->id)?->rendered);
    }

    public function test_a_text_kept_only_so_it_is_not_lost_is_never_the_one_in_force(): void
    {
        $this->publish('<p>Condiciones</p>');
        $shown = $this->versions()->versionInForce(self::PAGE);
        $this->versions()->keepReplaced(self::PAGE, new LegalPageSnapshotDTO('<p>Otro texto</p>', false), null);

        $this->assertSame($shown?->id, $this->versions()->versionInForce(self::PAGE)?->id);
    }

    public function test_there_is_none_for_a_page_with_no_text_nor_for_an_unknown_one(): void
    {
        $this->assertNull($this->versions()->versionInForce(self::PAGE));
        $this->assertNull($this->versions()->versionInForce('otra-pagina'));
        $this->assertSame(0, LegalPageVersionModel::query()->count());
    }

    public function test_a_label_that_cannot_be_read_is_said_and_keeps_nothing(): void
    {
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::failing());
        $this->publish('<p>Se borra {{plazo_baja}}</p>');

        try {
            $this->versions()->versionInForce(self::PAGE);
            $this->fail('A text that cannot be read has no version');
        } catch (LegalHistoryNotWritableException $exception) {
            $this->assertSame('unreadable', $exception->reason);
        }

        $this->assertSame(0, LegalPageVersionModel::query()->count());
    }

    public function test_with_the_version_already_kept_it_locks_nothing_and_asks_little(): void
    {
        $this->publish(TermsTemplate::content());
        $this->versions()->versionInForce(self::PAGE);
        $queries = [];
        DB::listen(static function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this->versions()->versionInForce(self::PAGE);

        $this->assertSame([], array_values(array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'for update'))));
        $this->assertLessThanOrEqual(5, count($queries), implode("\n", $queries));
    }

    public function test_a_name_that_ends_in_a_full_stop_does_not_double_the_one_of_its_sentence(): void
    {
        $this->settings()->set('legal_entity_name', 'Dados, S.L.');
        $this->publish('<p>Sin permiso de {{nombre}}.</p><p>Escriba a {{nombre}}, por favor.</p>');

        $version = $this->versions()->versionInForce(self::PAGE);

        $this->assertSame('<p>Sin permiso de Dados, S.L.</p><p>Escriba a Dados, S.L., por favor.</p>', LegalPageVersionModel::query()->find($version?->id)?->rendered);
    }

    private function publish(string $content): void
    {
        $this->settings()->set('legal_terms_content', $content);
        $this->settings()->set('legal_terms_published', '1');
    }

    private function settings(): SettingsServiceInterface
    {
        return $this->app->make(SettingsServiceInterface::class);
    }

    private function versions(): LegalPageVersionsInterface
    {
        return $this->app->make(LegalPageVersionsInterface::class);
    }
}
