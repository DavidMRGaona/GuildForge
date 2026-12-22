<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\PersonalData;

use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\Services\PersonalDataReaderInterface;
use App\Application\PersonalData\Services\PersonalDataSourceRegistryInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\PersonalDataSourceRegistry;
use App\Infrastructure\PersonalData\Sources\TwoFactorPersonalDataSource;
use ArrayObject;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\PersonalData\FakePersonalDataSource;
use Tests\TestCase;

/**
 * What an erasure keeps others from doing to the account meanwhile, seen from a second connection
 * (PostgreSQL only: SQLite has no row locks). The rows are committed, so that connection sees them,
 * and deleted at the end.
 */
final class PersonalDataErasureLockTest extends TestCase
{
    use RefreshDatabase;

    private const string SECOND = 'personal_data_lock';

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

        $this->handlesBefore = array_values(DB::table('user_profile_handles')->pluck('handle_hash')->map(static fn (mixed $hash): string => (string) $hash)->all());
        config(['database.connections.'.self::SECOND => config('database.connections.'.config('database.default'))]);
        $this->user = UserModel::factory()->create();
        DB::connection(self::SECOND)->statement("SET lock_timeout = '300ms'");
    }

    protected function tearDown(): void
    {
        if ($this->app === null) {
            parent::tearDown();

            return;
        }

        if ($this->user instanceof UserModel) {
            $this->user->forceDelete();
            // Address history outlives accounts on purpose; this test's own rows go, so later tests start clean
            DB::table('user_profile_handles')->whereNotIn('handle_hash', $this->handlesBefore)->delete();
        }

        DB::purge(self::SECOND);

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function erasures(): iterable
    {
        yield 'an erasure' => ['eraseFor', false];
        yield 'a preview' => ['previewErasure', false];
        yield 'a deactivated account' => ['eraseFor', true];
    }

    #[DataProvider('erasures')]
    public function test_a_change_to_the_account_waits_while_a_row_naming_it_does_not(string $call, bool $deactivated): void
    {
        $id = (string) $this->user?->id;
        if ($deactivated) {
            $this->user?->delete();
        }

        // Taken in key order: once before the two-factor source and once after it
        /** @var ArrayObject<int, array{change: bool, reference: bool}> $seen */
        $seen = new ArrayObject;
        $probe = function () use ($id, $seen): PersonalDataErasureDTO {
            $seen[] = [
                'change' => $this->waits(static fn (): int => DB::connection(self::SECOND)->table('users')->where('id', $id)->update(['updated_at' => now()])),
                // What inserting a row with a foreign key to the account asks for
                'reference' => $this->waits(static fn (): array => DB::connection(self::SECOND)->select('select 1 from users where id = ? for key share', [$id])),
            ];

            return PersonalDataErasureDTO::erased();
        };
        $registry = new PersonalDataSourceRegistry($this->app, new Repository(new ArrayStore));
        foreach (['core.first' => null, 'forum.last' => 'forum'] as $key => $module) {
            $this->app->instance('lock-probe-'.$key, new FakePersonalDataSource($key, erase: $probe));
            $registry->register('lock-probe-'.$key, $module);
        }
        $registry->register(TwoFactorPersonalDataSource::class);
        $this->app->instance(PersonalDataSourceRegistryInterface::class, $registry);

        $result = $this->app->make(PersonalDataReaderInterface::class)->{$call}(PersonalDataSubject::forAccount($id));

        $this->assertSame([], $result->failedSources);
        $this->assertTrue($result->isRead());
        $this->assertSame(array_fill(0, 2, ['change' => true, 'reference' => false]), $seen->getArrayCopy());
        $this->assertFalse($this->waits(static fn (): int => DB::connection(self::SECOND)->table('users')->where('id', $id)->update(['updated_at' => now()])), 'Released once it ends.');
    }

    /**
     * Whether the statement had to wait for a row somebody else holds.
     *
     * @param  \Closure(): mixed  $statement
     */
    private function waits(\Closure $statement): bool
    {
        try {
            $statement();
        } catch (QueryException $exception) {
            $this->assertSame('55P03', $exception->getCode(), 'Expected a lock timeout');

            return true;
        }

        return false;
    }
}
