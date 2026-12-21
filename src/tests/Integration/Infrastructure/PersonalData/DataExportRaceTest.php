<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\PersonalData;

use App\Application\PersonalData\Services\DataExportsInterface;
use App\Domain\PersonalData\Exceptions\DataExportRefusedException;
use App\Domain\PersonalData\Exports\DataExportStatus;
use App\Infrastructure\Persistence\Eloquent\Models\PersonalDataExportModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\Exports\DataExportFiles;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Two requests for a copy of the same account's data at once, on two real connections (PostgreSQL only:
 * SQLite has no row locks): the second waits for the first and is then refused, so only one a day is
 * ever registered (core#1058). The rows are committed and deleted at the end.
 */
final class DataExportRaceTest extends TestCase
{
    use RefreshDatabase;

    private const string SECOND = 'data_export_race';

    /** @var list<string> */
    protected array $connectionsToTransact = [];

    private ?UserModel $user = null;

    /** @var list<string> */
    private array $handlesBefore = [];

    protected function setUp(): void
    {
        // Before the application boots: with no wrapping transaction, booting it on SQLite would
        // leave the in-memory database marked as migrated for the next test classes
        $connection = getenv('DB_CONNECTION') ?: ($_ENV['DB_CONNECTION'] ?? '');
        if ($connection !== 'pgsql') {
            $this->markTestSkipped('Row locks need PostgreSQL');
        }

        parent::setUp();

        Notification::fake();
        Queue::fake();
        $this->handlesBefore = array_values(DB::table('user_profile_handles')->pluck('handle_hash')->map(static fn (mixed $hash): string => (string) $hash)->all());
        config(['database.connections.'.self::SECOND => config('database.connections.'.config('database.default'))]);
        $this->user = UserModel::factory()->create();
    }

    protected function tearDown(): void
    {
        if ($this->app === null) {
            parent::tearDown();

            return;
        }

        DB::setDefaultConnection((string) config('database.default'));
        if ($this->user instanceof UserModel) {
            $this->user->forceDelete();
            // Address history outlives accounts on purpose; this test's own rows go, so later tests start clean
            DB::table('user_profile_handles')->whereNotIn('handle_hash', $this->handlesBefore)->delete();
        }

        DB::purge(self::SECOND);

        parent::tearDown();
    }

    public function test_two_requests_at_once_register_one(): void
    {
        $default = (string) config('database.default');
        $userId = (string) $this->user?->id;
        DB::connection($default)->beginTransaction();
        $this->exports()->request($userId);

        DB::setDefaultConnection(self::SECOND);
        DB::connection(self::SECOND)->statement("SET lock_timeout = '300ms'");
        try {
            $this->exports()->request($userId);
            $this->fail('The second request read the account without waiting for the lock');
        } catch (QueryException $exception) {
            $this->assertSame('55P03', $exception->getCode(), 'Expected a lock timeout');
        } finally {
            DB::setDefaultConnection($default);
        }

        DB::connection($default)->commit();

        DB::setDefaultConnection(self::SECOND);
        try {
            $this->exports()->request($userId);
            $this->fail('The second request was registered too');
        } catch (DataExportRefusedException $exception) {
            $this->assertSame('too_soon', $exception->reason->value);
        } finally {
            DB::setDefaultConnection($default);
        }

        $this->assertSame(1, PersonalDataExportModel::query()->where('user_id', $userId)->count());
    }

    /**
     * Without waiting, it would read the request before the file's name is there and leave the file
     * behind, or take the locks the other way round and end in a deadlock.
     */
    public function test_letting_them_go_waits_for_a_copy_being_handed_over(): void
    {
        Storage::fake(DataExportFiles::DISK);
        $default = (string) config('database.default');
        $userId = (string) $this->user?->id;
        $file = Str::random(40).'.zip';
        Storage::disk(DataExportFiles::DISK)->put($file, 'zip');
        $export = PersonalDataExportModel::query()->create(['user_id' => $userId, 'status' => DataExportStatus::Pending, 'requested_at' => now()]);

        // As the job does when it hands a copy over
        DB::connection($default)->beginTransaction();
        UserModel::query()->lockForUpdate()->find($userId);

        DB::setDefaultConnection(self::SECOND);
        DB::connection(self::SECOND)->statement("SET lock_timeout = '300ms'");
        try {
            $this->exports()->forget($userId);
            $this->fail('It did not wait for the account');
        } catch (QueryException $exception) {
            $this->assertSame('55P03', $exception->getCode(), 'Expected a lock timeout');
        } finally {
            DB::setDefaultConnection($default);
        }

        $export->update(['status' => DataExportStatus::Ready, 'ready_at' => now(), 'expires_at' => now()->addWeek(), 'file' => $file]);
        DB::connection($default)->commit();

        $this->exports()->forget($userId);
        Storage::disk(DataExportFiles::DISK)->assertMissing($file);
        $this->assertSame(0, PersonalDataExportModel::query()->where('user_id', $userId)->count());
    }

    private function exports(): DataExportsInterface
    {
        return $this->app->make(DataExportsInterface::class);
    }
}
