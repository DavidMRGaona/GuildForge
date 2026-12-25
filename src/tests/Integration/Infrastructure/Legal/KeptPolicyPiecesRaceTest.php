<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\Legal;

use App\Application\Legal\Services\PolicyPiecesKeeperInterface;
use App\Domain\Legal\Enums\PolicyPiecesReviewOutcome;
use App\Infrastructure\Persistence\Eloquent\Models\KeptPolicyPiecesModel;
use App\Infrastructure\Persistence\Eloquent\Models\ModuleModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\Legal\WritesPolicyModules;
use Tests\TestCase;

/**
 * A review and an uninstall at once, on two real connections (PostgreSQL only: SQLite has no row locks). The
 * uninstall deleted the module's row and has not committed: a review that read the module before waits for it,
 * and never leaves a text behind of a module that is gone (core#1288).
 *
 * The rows are committed (no wrapping transaction, so the second connection sees them) and deleted at the end.
 */
final class KeptPolicyPiecesRaceTest extends TestCase
{
    use RefreshDatabase;
    use WritesPolicyModules;

    private const string SECOND = 'kept_pieces_race';

    /** @var list<string> */
    protected array $connectionsToTransact = [];

    protected function setUp(): void
    {
        // Before the application boots: with no wrapping transaction, booting it on SQLite would leave the
        // in-memory database marked as migrated for the next test classes
        $connection = getenv('DB_CONNECTION') ?: ($_ENV['DB_CONNECTION'] ?? '');
        if ($connection !== 'pgsql') {
            $this->markTestSkipped('Row locks need PostgreSQL');
        }

        parent::setUp();
        $this->useModulesFolder();
        config(['database.connections.'.self::SECOND => config('database.connections.'.config('database.default'))]);
    }

    protected function tearDown(): void
    {
        if ($this->app === null) {
            parent::tearDown();

            return;
        }

        DB::setDefaultConnection((string) config('database.default'));
        ModuleModel::query()->where('name', 'book-club')->delete();
        KeptPolicyPiecesModel::query()->where('module', 'book-club')->delete();
        DB::purge(self::SECOND);
        File::deleteDirectory($this->modulesPath);

        parent::tearDown();
    }

    public function test_a_review_waits_for_an_uninstall_and_leaves_no_text_behind_it(): void
    {
        $this->writeModule('1.0.0', migration: false);
        $manifest = File::json($this->modulesPath.'/book-club/module.json');
        ModuleModel::factory()->disabled()->create([
            'name' => 'book-club',
            'version' => '1.0.0',
            'namespace' => $manifest['namespace'],
            'provider' => $manifest['provider'],
            'path' => $this->modulesPath.'/book-club',
            'installed_at' => now(),
        ]);
        $first = (string) config('database.default');

        DB::connection($first)->beginTransaction();
        ModuleModel::query()->where('name', 'book-club')->delete();

        DB::setDefaultConnection(self::SECOND);
        DB::connection(self::SECOND)->statement("SET lock_timeout = '300ms'");

        try {
            $review = $this->app->make(PolicyPiecesKeeperInterface::class)->review('book-club');
            // The row is still there for this connection: it gave up waiting for the lock
            $this->assertSame(PolicyPiecesReviewOutcome::Refused, $review->outcome);
            $this->assertSame('failed', $review->reason);
        } finally {
            DB::setDefaultConnection($first);
            DB::connection($first)->commit();
        }

        $this->assertSame(0, KeptPolicyPiecesModel::query()->where('module', 'book-club')->count());
    }
}
