<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\Legal;

use App\Application\Legal\Services\LegalVersionRedactionInterface;
use App\Domain\Legal\Enums\LegalRedactionRefusal;
use App\Domain\Legal\Exceptions\LegalRedactionRefusedException;
use App\Infrastructure\Persistence\Eloquent\Models\LegalPageVersionModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Two people covering data in the versions of the legal pages at once, and one saving meanwhile (core#1286). Two real
 * connections (PostgreSQL only): while the first covering holds its rows, the other person's runs on its own connection.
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

    /** @var list<string> */
    private array $handlesBefore = [];

    private bool $adminRoleExisted = true;

    protected function setUp(): void
    {
        // Before the application boots: with no wrapping transaction, booting it on SQLite would
        // leave the in-memory database marked as migrated for the next test classes
        $connection = getenv('DB_CONNECTION') ?: ($_ENV['DB_CONNECTION'] ?? '');
        if ($connection !== 'pgsql') {
            $this->markTestSkipped('Row locks need PostgreSQL');
        }

        parent::setUp();

        $this->handlesBefore = array_values(DB::table('user_profile_handles')->pluck('handle_hash')->map(static fn (mixed $hash): string => (string) $hash)->all());
        $this->adminRoleExisted = RoleModel::query()->where('name', 'admin')->exists();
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
        // Address history outlives accounts on purpose; this test's own rows go, so later tests start clean
        DB::table('user_profile_handles')->whereNotIn('handle_hash', $this->handlesBefore)->delete();
        if (! $this->adminRoleExisted) {
            RoleModel::query()->where('name', 'admin')->delete();
        }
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

    /**
     * What the first covering lets others do once it has its rows.
     */
    private function onceLocked(callable $does): void
    {
        $done = false;
        DB::listen(static function (QueryExecuted $query) use (&$done, $does): void {
            if (! $done && $query->connectionName !== self::SECOND && str_contains($query->sql, 'for update')) {
                $done = true;
                $does($query);
            }
        });
    }

    /**
     * @return array<string, list<string>> every place of those versions that says the datum
     */
    private function places(string $datum, string ...$versions): array
    {
        $places = [];

        foreach ($this->redaction()->search((string) $this->admin?->id, $datum)->groups as $group) {
            foreach (array_intersect_key($group->versions, array_flip($versions)) as $id => $version) {
                $places[$id] = [...$places[$id] ?? [], ...$version['places']];
            }
        }

        return $places;
    }

    private function redaction(): LegalVersionRedactionInterface
    {
        return $this->app->make(LegalVersionRedactionInterface::class);
    }

    /**
     * @param  array<string, list<string>>  $places
     */
    private function cover(string $datum, array $places): ?LegalRedactionRefusal
    {
        try {
            $this->redaction()->cover((string) $this->admin?->id, $datum, $places);
        } catch (LegalRedactionRefusedException $exception) {
            return $exception->reason;
        }

        return null;
    }

    private function content(string $id): string
    {
        return (string) DB::table('legal_page_versions')->where('id', $id)->value('content');
    }

    public function test_two_people_covering_at_once_never_undo_each_other(): void
    {
        $one = $this->row('<p>'.self::DATUM.' y Calle Mayor 3</p>', 30);
        $two = $this->row('<p>Otra vez '.self::DATUM.' y Calle Mayor 3</p>', 20);
        DB::table('legal_page_versions')->insert([$one, $two, $this->row('<p>Sin datos</p>', 10)]);
        $mine = $this->places(self::DATUM, $one['id'], $two['id']);
        // The other person starts from the other end
        $theirs = array_reverse($this->places('Calle Mayor 3', $one['id'], $two['id']));
        $meanwhile = 'not run';

        $this->onceLocked(function () use ($theirs, &$meanwhile): void {
            $default = DB::getDefaultConnection();
            DB::setDefaultConnection(self::SECOND);
            DB::statement("set lock_timeout = '300ms'");
            $meanwhile = $this->cover('Calle Mayor 3', $theirs);
            DB::setDefaultConnection($default);
        });

        $this->assertNull($this->cover(self::DATUM, $mine));
        $this->assertSame(LegalRedactionRefusal::Unavailable, $meanwhile, 'It waits for the rows, all of them, and gives up with nothing done');
        $this->assertSame('<p>[dato retirado] y Calle Mayor 3</p>', $this->content($one['id']));

        // Once the first one is done what they were shown has moved: they look again
        $this->assertSame(LegalRedactionRefusal::Changed, $this->cover('Calle Mayor 3', $theirs));
        $this->assertNull($this->cover('Calle Mayor 3', $this->places('Calle Mayor 3', $one['id'], $two['id'])));
        $this->assertSame('<p>[dato retirado] y [dato retirado]</p>', $this->content($one['id']));
        $this->assertSame('<p>Otra vez [dato retirado] y [dato retirado]</p>', $this->content($two['id']));
        $this->assertSame(4, DB::table('legal_page_version_coverings')->count());
    }

    /** One query, by id: two people never hold what the other waits for */
    public function test_every_row_is_locked_at_once_in_the_same_order(): void
    {
        $rows = array_map(fn (int $minutes): array => $this->row('<p>'.self::DATUM.'</p>', $minutes), [40, 30, 20]);
        DB::table('legal_page_versions')->insert([...$rows, $this->row('<p>Sin datos</p>', 10)]);
        $places = array_reverse($this->places(self::DATUM, ...array_column($rows, 'id')));
        $locks = [];
        DB::listen(static function (QueryExecuted $query) use (&$locks): void {
            if (str_contains($query->sql, 'for update')) {
                $locks[] = $query->sql;
            }
        });

        $this->assertNull($this->cover(self::DATUM, $places));

        $this->assertCount(1, $locks);
        $this->assertStringContainsString('order by "id" asc for update', $locks[0]);
    }

    public function test_a_version_saved_while_covering_is_not_touched(): void
    {
        $old = $this->row('<p>'.self::DATUM.'</p>', 30);
        $latest = $this->row('<p>Hoy '.self::DATUM.'</p>', 10);
        $saved = $this->row('<p>Se acaba de guardar '.self::DATUM.'</p>', 0);
        DB::table('legal_page_versions')->insert([$old, $latest]);
        $this->onceLocked(static fn () => DB::connection(self::SECOND)->table('legal_page_versions')->insert($saved));

        $this->assertNull($this->cover(self::DATUM, $this->places(self::DATUM, $old['id'])));

        $this->assertSame('<p>[dato retirado]</p>', $this->content($old['id']));
        $this->assertSame($latest['content'], $this->content($latest['id']));
        $this->assertSame($saved['content'], $this->content($saved['id']));
    }
}
