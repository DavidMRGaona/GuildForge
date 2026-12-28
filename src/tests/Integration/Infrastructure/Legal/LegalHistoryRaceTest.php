<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\Legal;

use App\Application\Legal\DTOs\LegalPageSnapshotDTO;
use App\Application\Legal\DTOs\LegalPageVersionDTO;
use App\Application\Legal\Services\LegalPageVersionsInterface;
use App\Application\Legal\Services\LegalTextStoreInterface;
use App\Domain\Legal\Exceptions\LegalHistoryNotWritableException;
use App\Filament\Pages\Settings\LegalPagesSettings;
use App\Infrastructure\Persistence\Eloquent\Models\LegalPageVersionModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\SettingModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Services\LegalPageService;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A save of the legal pages and the daily review racing on two real connections (PostgreSQL only: SQLite has no row
 * locks). The save holds the rows of the four texts until it commits; the review and a second save wait for them (they
 * give up after a short timeout, which proves they waited instead of reading half way), and once the first committed
 * they find its work done.
 *
 * The rows are committed (no wrapping transaction, so the second connection sees them) and deleted at the end.
 */
final class LegalHistoryRaceTest extends TestCase
{
    use RefreshDatabase;

    private const string SECOND = 'legal_history_race';

    private const string PAGE = 'politica-de-privacidad';

    /** @var list<string> */
    protected array $connectionsToTransact = [];

    private UserModel $user;

    /** @var list<string> */
    private array $handlesBefore = [];

    private bool $adminRoleExisted = true;

    protected function setUp(): void
    {
        // Before the application boots: with no wrapping transaction, booting it on SQLite would leave the in-memory
        // database marked as migrated for the next test classes
        $connection = getenv('DB_CONNECTION') ?: ($_ENV['DB_CONNECTION'] ?? '');
        if ($connection !== 'pgsql') {
            $this->markTestSkipped('Row locks need PostgreSQL');
        }

        parent::setUp();

        $this->handlesBefore = array_values(DB::table('user_profile_handles')->pluck('handle_hash')->map(static fn (mixed $hash): string => (string) $hash)->all());
        $this->adminRoleExisted = RoleModel::query()->where('name', 'admin')->exists();
        $default = (string) config('database.default');
        config(['database.connections.'.self::SECOND => config('database.connections.'.$default)]);

        // The rows a save locks must exist, or there is nothing to lock
        foreach (LegalPageService::LEGAL_PAGES as $page) {
            SettingModel::query()->updateOrCreate(['key' => $page['prefix'].'content'], ['value' => '<p>Texto antiguo</p>']);
            SettingModel::query()->updateOrCreate(['key' => $page['prefix'].'published'], ['value' => '1']);
        }

        $this->user = UserModel::factory()->admin()->create();
    }

    protected function tearDown(): void
    {
        if ($this->app === null) {
            parent::tearDown();

            return;
        }

        DB::setDefaultConnection((string) config('database.default'));

        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        LegalPageVersionModel::query()->delete();
        $keys = [];

        foreach (LegalPageService::LEGAL_PAGES as $page) {
            $keys[] = $page['prefix'].'content';
            $keys[] = $page['prefix'].'published';
        }

        SettingModel::query()->whereIn('key', $keys)->delete();

        if (isset($this->user)) {
            $this->user->forceDelete();
            DB::table('user_profile_handles')->whereNotIn('handle_hash', $this->handlesBefore)->delete();
        }
        if (! $this->adminRoleExisted) {
            RoleModel::query()->where('name', 'admin')->delete();
        }
        DB::purge(self::SECOND);

        parent::tearDown();
    }

    private function versions(): LegalPageVersionsInterface
    {
        return $this->app->make(LegalPageVersionsInterface::class);
    }

    /**
     * Runs on the second connection, which gives up waiting for a lock after a short while.
     *
     * @template T
     *
     * @param  callable(): T  $call
     * @return T
     */
    private function onTheSecondConnection(callable $call): mixed
    {
        $default = (string) config('database.default');
        DB::connection(self::SECOND)->statement("SET lock_timeout = '300ms'");
        DB::setDefaultConnection(self::SECOND);

        try {
            return $call();
        } finally {
            DB::setDefaultConnection($default);
        }
    }

    public function test_a_save_waits_for_the_rows_another_save_holds(): void
    {
        $this->actingAs($this->user);
        Filament::setCurrentPanel('admin');
        $default = (string) config('database.default');
        $store = $this->app->make(LegalTextStoreInterface::class);

        DB::connection($default)->beginTransaction();
        $store->read(lock: true);

        try {
            $this->onTheSecondConnection(function (): void {
                Livewire::test(LegalPagesSettings::class)
                    ->set('data.legal_entity_phone', '600000000')
                    ->call('save');
            });
            $this->fail('The second save read the rows without waiting for the lock');
        } catch (QueryException $exception) {
            $this->assertSame('55P03', $exception->getCode(), 'Expected a lock timeout');
        } finally {
            DB::connection($default)->rollBack();
        }
    }

    public function test_two_first_saves_on_a_site_with_no_text_wait_for_each_other(): void
    {
        $default = (string) config('database.default');
        $store = $this->app->make(LegalTextStoreInterface::class);

        // A site that never saved a legal text: the rows are not there to be locked
        $keys = [];

        foreach (LegalPageService::LEGAL_PAGES as $page) {
            $keys[] = $page['prefix'].'content';
            $keys[] = $page['prefix'].'published';
        }

        SettingModel::query()->whereIn('key', $keys)->delete();
        $this->assertSame(0, SettingModel::query()->whereIn('key', $keys)->count());

        DB::connection($default)->beginTransaction();
        $store->readForSave();

        try {
            $this->onTheSecondConnection(fn (): array => $this->app->make(LegalTextStoreInterface::class)->readForSave());
            $this->fail('The second first save did not wait for the first');
        } catch (QueryException $exception) {
            $this->assertSame('55P03', $exception->getCode(), 'Expected a lock timeout');
        } finally {
            DB::connection($default)->rollBack();
        }

        $this->assertSame(0, SettingModel::query()->whereIn('key', $keys)->count(), 'A save that does not happen leaves no rows');
    }

    public function test_two_accounts_created_at_once_just_after_a_change_keep_a_single_version(): void
    {
        $default = (string) config('database.default');

        // The first one holds the rows, keeps the version of the new text and has not committed yet
        DB::connection($default)->beginTransaction();
        $first = $this->versions()->versionInForce(self::PAGE);

        try {
            $this->onTheSecondConnection(fn (): ?LegalPageVersionDTO => $this->versions()->versionInForce(self::PAGE));
            $this->fail('The second one did not wait for the version of the first');
        } catch (LegalHistoryNotWritableException) {
            // It waited, and gave up: nothing was written
        }

        DB::connection($default)->commit();
        $second = $this->onTheSecondConnection(fn (): ?LegalPageVersionDTO => $this->versions()->versionInForce(self::PAGE));

        $this->assertNotNull($first);
        $this->assertSame($first->id, $second?->id);
        $this->assertSame(1, LegalPageVersionModel::query()->where('page', self::PAGE)->count());
    }

    public function test_the_daily_review_waits_for_a_save_in_progress_and_then_finds_nothing_to_do(): void
    {
        $default = (string) config('database.default');
        $actor = (string) $this->user->id;
        $old = new LegalPageSnapshotDTO('<p>Texto antiguo</p>', true);
        $new = new LegalPageSnapshotDTO('<p>Texto nuevo</p>', true);
        $store = $this->app->make(LegalTextStoreInterface::class);

        // The page already has its history
        $this->versions()->recordChange(self::PAGE, new LegalPageSnapshotDTO('', false), $old, $actor);

        // A save in progress: rows locked, new text written and its version kept, not committed yet
        DB::connection($default)->beginTransaction();
        $store->read(lock: true);
        SettingModel::query()->where('key', 'legal_privacy_content')->update(['value' => $new->content]);
        $this->versions()->recordChange(self::PAGE, $old, $new, $actor);

        try {
            $this->onTheSecondConnection(fn (): bool => $this->versions()->reviewCurrent(self::PAGE));
            $this->fail('The review read the page without waiting for the save');
        } catch (LegalHistoryNotWritableException) {
            // It waited, and gave up: nothing was written
        }

        DB::connection($default)->commit();

        $this->assertFalse($this->onTheSecondConnection(fn (): bool => $this->versions()->reviewCurrent(self::PAGE)), 'The save is already the last version');
        $this->assertSame(['saved', 'saved'], LegalPageVersionModel::query()->where('page', self::PAGE)->orderBy('created_at')->orderBy('id')->pluck('reason')->all());
    }
}
