<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\Legal;

use App\Application\Legal\Services\LegalVersionRedactionInterface;
use App\Infrastructure\Persistence\Eloquent\Models\LegalPageVersionModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Services\LegalPageService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * A version saved while a datum is being covered everywhere is the page's latest one, and the latest is never covered
 * (core#1286). Two real connections (PostgreSQL only): the covering holds its transaction open while another connection
 * commits the newer version.
 *
 * The rows are committed (no wrapping transaction, so the second connection sees them) and deleted at the end.
 */
final class LegalVersionRedactionRaceTest extends TestCase
{
    use RefreshDatabase;

    private const string SECOND = 'legal_redaction_race';

    private const string PAGE = 'politica-de-privacidad';

    private const string DATUM = 'ana.perez@ejemplo.org';

    /** @var list<string> */
    protected array $connectionsToTransact = [];

    private ?UserModel $admin = null;

    protected function setUp(): void
    {
        // Before the application boots: with no wrapping transaction, booting it on SQLite would
        // leave the in-memory database marked as migrated for the next test classes
        $connection = getenv('DB_CONNECTION') ?: ($_ENV['DB_CONNECTION'] ?? '');
        if ($connection !== 'pgsql') {
            $this->markTestSkipped('Row locks need PostgreSQL');
        }

        parent::setUp();

        $default = (string) config('database.default');
        config(['database.connections.'.self::SECOND => config('database.connections.'.$default)]);
        LegalPageVersionModel::query()->delete();
        $this->admin = UserModel::factory()->admin()->create();
    }

    protected function tearDown(): void
    {
        if ($this->app === null) {
            parent::tearDown();

            return;
        }

        DB::setDefaultConnection((string) config('database.default'));
        LegalPageVersionModel::query()->delete();
        $this->admin?->forceDelete();
        DB::purge(self::SECOND);

        parent::tearDown();
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $content, int $minutesAgo): array
    {
        return [
            'id' => (string) Str::uuid7(),
            'page' => self::PAGE,
            'kind' => 'own',
            'reason' => 'saved',
            'content' => $content,
            'rendered' => $content,
            'published' => true,
            'fingerprint' => str_repeat('a', 64),
            'changed_by' => null,
            'created_at' => now()->subMinutes($minutesAgo),
        ];
    }

    public function test_a_version_saved_while_covering_everywhere_is_not_covered(): void
    {
        $old = $this->row('<p>'.self::DATUM.'</p>', 30);
        $older = $this->row('<p>Otra vez '.self::DATUM.'</p>', 20);
        $latest = $this->row('<p>Sin datos</p>', 10);
        $saved = $this->row('<p>Se acaba de guardar '.self::DATUM.'</p>', 0);
        DB::table('legal_page_versions')->insert([$old, $older, $latest]);

        // Once the newest version of every page has been looked up, another request saves a new one
        $lookups = 0;
        DB::listen(function (QueryExecuted $query) use (&$lookups, $saved): void {
            if (str_contains($query->sql, 'order by "created_at" desc') && ++$lookups === count(LegalPageService::LEGAL_PAGES)) {
                DB::connection(self::SECOND)->table('legal_page_versions')->insert($saved);
            }
        });

        $result = $this->app->make(LegalVersionRedactionInterface::class)->cover((string) $this->admin?->id, $old['id'], self::DATUM, everywhere: true);

        $this->assertSame(2, $result->versions);
        $this->assertGreaterThanOrEqual(1, $lookups);
        $this->assertStringContainsString(self::DATUM, (string) DB::table('legal_page_versions')->where('id', $saved['id'])->value('content'), 'The version saved meanwhile is the latest one and stays as it was');
        $this->assertNull(DB::table('legal_page_versions')->where('id', $saved['id'])->value('redacted_at'));
    }
}
