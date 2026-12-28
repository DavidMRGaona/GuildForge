<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\Authorization;

use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\TwoFactor\Services\TwoFactorStatusReaderInterface;
use App\Infrastructure\Authorization\Services\AuthorizationCacheVersion;
use App\Infrastructure\Authorization\Services\AuthorizationService;
use App\Infrastructure\Persistence\Eloquent\Models\PermissionModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use Illuminate\Bus\Queueable;
use Illuminate\Cache\Events\RetrievingKey;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * A request or job asks for the same person's roles hundreds of times, so it reads them from the
 * cache once (core#1414). What it remembers never outlives what the cache would have answered.
 */
final class AuthorizationLookupMemoryTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string PERMISSION = 'events.create';

    private AuthorizationServiceInterface $authorization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->authorization = app(AuthorizationServiceInterface::class);
    }

    public function test_roles_and_permissions_are_read_from_the_cache_once_per_request(): void
    {
        $user = $this->holder();
        $this->authorization->can($user, self::PERMISSION);
        $this->startAnotherRequest();

        // Both tokens, the roles and the permissions
        $this->assertSame(4, $this->cacheReadsDuring(fn (): bool => $this->authorization->can($user, self::PERMISSION)));
        $this->assertSame(0, $this->cacheReadsDuring(function () use ($user): void {
            $this->assertTrue($this->authorization->can($user, self::PERMISSION));
            $this->assertFalse($this->authorization->can($user, 'events.delete'));
            $this->assertFalse($this->authorization->hasRole($user, 'admin'));
            // Another instance in the same request, and the same person loaded again
            $this->assertTrue((new AuthorizationService)->can(UserModel::query()->findOrFail($user->id), self::PERMISSION));
        }));

        $this->startAnotherRequest();
        $this->assertSame(4, $this->cacheReadsDuring(fn (): bool => $this->authorization->can($user, self::PERMISSION)));
    }

    public function test_an_answer_read_from_the_database_is_remembered_too(): void
    {
        $user = $this->holder();
        $this->startAnotherRequest();
        $this->assertTrue($this->authorization->can($user, self::PERMISSION));

        $this->assertSame(0, $this->cacheReadsDuring(fn (): bool => $this->authorization->can($user, self::PERMISSION)));
    }

    public function test_each_person_gets_their_own_answer(): void
    {
        $holder = $this->holder();
        $other = UserModel::factory()->create();

        $this->assertTrue($this->authorization->can($holder, self::PERMISSION));
        $this->assertFalse($this->authorization->can($other, self::PERMISSION));
        $this->assertTrue($this->authorization->can($holder, self::PERMISSION));
        $this->assertFalse($this->authorization->can($other, self::PERMISSION));
    }

    public function test_a_change_made_by_another_process_is_read_by_the_next_request(): void
    {
        $user = $this->holder();
        $this->assertTrue($this->authorization->can($user, self::PERMISSION));

        self::revokeFromAnotherProcess((string) $user->id);

        // As the tokens, the answer stays the same until this request ends
        $this->assertTrue($this->authorization->can($user, self::PERMISSION));
        $this->startAnotherRequest();
        $this->assertFalse($this->authorization->can($user, self::PERMISSION));
    }

    /**
     * @return array<string, array{Closure(AuthorizationServiceInterface, UserModel): void}>
     */
    public static function invalidations(): array
    {
        return [
            'everybody' => [static fn (AuthorizationServiceInterface $authorization, UserModel $user) => $authorization->invalidateCache()],
            'one person' => [static fn (AuthorizationServiceInterface $authorization, UserModel $user) => $authorization->invalidateCacheFor($user)],
        ];
    }

    /**
     * @param  Closure(AuthorizationServiceInterface, UserModel): void  $invalidate
     */
    #[DataProvider('invalidations')]
    public function test_an_invalidation_drops_the_answer_before_the_commit_and_again_after_it(Closure $invalidate): void
    {
        $user = $this->holder();
        $this->assertTrue($this->authorization->can($user, self::PERMISSION));

        DB::transaction(function () use ($invalidate, $user): void {
            $user->roles()->detach();
            $invalidate($this->authorization, $user);

            // Back to the cache for the roles and the permissions, and every time until the commit
            $this->assertSame(2, $this->cacheReadsDuring(fn (): bool => $this->authorization->can($user, self::PERMISSION)));
            $this->assertSame(2, $this->cacheReadsDuring(fn (): bool => $this->authorization->can($user, self::PERMISSION)));
        });

        $this->assertFalse($this->authorization->can($user, self::PERMISSION));
        $this->assertSame(0, $this->cacheReadsDuring(fn (): bool => $this->authorization->can($user, self::PERMISSION)));
    }

    /**
     * @param  Closure(AuthorizationServiceInterface, UserModel): void  $invalidate
     */
    #[DataProvider('invalidations')]
    public function test_an_answer_read_between_the_commit_and_the_new_token_is_left_behind(Closure $invalidate): void
    {
        $user = $this->holder();
        $this->assertTrue($this->authorization->can($user, self::PERMISSION));
        $seen = null;

        DB::transaction(function () use ($invalidate, $user, &$seen): void {
            // Waits for the commit too, and runs before the token is replaced
            DB::afterCommit(function () use ($user, &$seen): void {
                $seen = $this->authorization->can($user, self::PERMISSION);
            });
            $user->roles()->detach();
            $invalidate($this->authorization, $user);
        });

        $this->assertTrue($seen, 'read under the old token');
        $this->assertFalse($this->authorization->can($user, self::PERMISSION));
    }

    public function test_a_change_to_one_person_keeps_what_is_remembered_of_the_others(): void
    {
        $changed = $this->holder();
        $other = $this->holder();
        $this->authorization->can($changed, self::PERMISSION);
        $this->authorization->can($other, self::PERMISSION);

        $this->authorization->syncRoles($changed, []);

        $this->assertFalse($this->authorization->can($changed, self::PERMISSION));
        $this->assertSame(0, $this->cacheReadsDuring(fn (): bool => $this->authorization->can($other, self::PERMISSION)));
    }

    public function test_nothing_read_inside_a_transaction_survives_its_rollback(): void
    {
        // Its own entry is undone with the transaction, which nothing tells the request
        Cache::setDefaultDriver('database');
        $user = UserModel::factory()->create();
        $role = $this->roleWithPermission();

        try {
            DB::transaction(function () use ($role, $user): void {
                $user->roles()->attach($role->id);
                $this->assertTrue($this->authorization->can($user, self::PERMISSION));

                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException $exception) {
            $this->assertSame('rollback', $exception->getMessage());
        }

        $this->assertFalse($this->authorization->can($user, self::PERMISSION));
        $this->assertFalse($this->authorization->hasRole($user, $role->name));
    }

    public function test_an_answer_worked_out_while_the_two_factor_reader_failed_is_not_remembered(): void
    {
        $role = $this->roleWithPermission();
        $role->update(['requires_two_factor' => true]);
        $user = UserModel::factory()->create();
        $user->roles()->attach($role->id);
        $reader = Mockery::mock(TwoFactorStatusReaderInterface::class);
        // Roles and permissions each ask it once per check: down for the first check only
        $reader->shouldReceive('isEnabled')->twice()->andThrow(new RuntimeException('reader down'));
        $reader->shouldReceive('isEnabled')->andReturnTrue();
        $this->app->instance(TwoFactorStatusReaderInterface::class, $reader);

        $this->assertFalse($this->authorization->can($user, self::PERMISSION));
        // In the same request, as soon as the reader answers
        $this->assertTrue($this->authorization->can($user, self::PERMISSION));
    }

    public function test_an_answer_given_while_the_cache_is_down_is_not_remembered(): void
    {
        $user = $this->holder();
        $this->startAnotherRequest();
        $working = Cache::getFacadeRoot();
        $broken = Mockery::mock(Repository::class);
        $broken->shouldReceive('get', 'put', 'forever', 'forget')->andThrow(new RuntimeException('cache down'));
        Cache::swap($broken);
        $this->assertTrue($this->authorization->can($user, self::PERMISSION));

        // No token was read, so nothing would tell that answer is old
        $user->roles()->detach();
        $this->assertFalse($this->authorization->can($user, self::PERMISSION));
        Cache::swap($working);
        $this->assertFalse($this->authorization->can($user, self::PERMISSION));
    }

    public function test_a_failed_invalidation_leaves_nothing_remembered(): void
    {
        $user = $this->holder();
        $this->assertTrue($this->authorization->can($user, self::PERMISSION));
        $user->roles()->detach();
        $working = Cache::getFacadeRoot();
        $broken = Mockery::mock(Repository::class);
        $broken->shouldReceive('get', 'put', 'forever', 'forget')->andThrow(new RuntimeException('cache down'));
        Cache::swap($broken);

        try {
            $this->authorization->invalidateCacheFor($user);
            $this->fail('The failed invalidation must reach the caller');
        } catch (RuntimeException $exception) {
            $this->assertSame('cache down', $exception->getMessage());
        }

        $this->assertFalse($this->authorization->can($user, self::PERMISSION));
        Cache::swap($working);
    }

    public function test_a_process_that_never_starts_another_request_does_not_keep_the_answer_for_good(): void
    {
        $user = $this->holder();
        $this->assertTrue($this->authorization->can($user, self::PERMISSION));
        $user->roles()->detach();

        // The cached entry expires, as it does for everybody
        $this->travel(61)->minutes();

        $this->assertFalse($this->authorization->can($user, self::PERMISSION));
    }

    public function test_an_answer_is_remembered_for_a_minute_at_most(): void
    {
        $this->freezeSecond();
        $user = $this->holder();
        $this->assertTrue($this->authorization->can($user, self::PERMISSION));
        $user->roles()->detach();
        Cache::flush();

        $this->travel(59)->seconds();
        $this->assertTrue($this->authorization->can($user, self::PERMISSION));

        $this->travel(1)->seconds();
        $this->assertFalse($this->authorization->can($user, self::PERMISSION));
    }

    public function test_a_clock_set_back_does_not_make_an_answer_last_longer(): void
    {
        $this->freezeSecond();
        $user = $this->holder();
        $this->assertTrue($this->authorization->can($user, self::PERMISSION));
        $user->roles()->detach();
        Cache::flush();

        $this->travel(-61)->seconds();

        $this->assertFalse($this->authorization->can($user, self::PERMISSION));
    }

    public function test_old_answers_are_let_go_when_anybody_is_asked_about(): void
    {
        $this->freezeSecond();
        $user = $this->holder();
        $role = (string) $user->roles()->value('name');
        $this->authorization->can($user, self::PERMISSION);
        $this->assertStringContainsString($role, print_r(app(AuthorizationCacheVersion::class), true));

        $this->travel(61)->seconds();
        $this->authorization->can(UserModel::factory()->create(), self::PERMISSION);

        // A long command goes through every account: it must not hold them all until it ends
        $this->assertStringNotContainsString($role, print_r(app(AuthorizationCacheVersion::class), true));
    }

    public function test_a_worker_keeps_nothing_from_one_job_to_the_next(): void
    {
        $user = $this->holder();
        CheckPermissionJob::$seen = [];
        // The first job checks it, and another process takes the role away before the job ends
        dispatch((new CheckPermissionJob((string) $user->id, self::PERMISSION, thenRevokedElsewhere: true))->onConnection('database'));
        dispatch((new CheckPermissionJob((string) $user->id, self::PERMISSION))->onConnection('database'));

        // One worker process for both, so it is the worker that drops what a job remembered. The
        // memory limit counts the test runner's own, or it would stop after the first job
        Artisan::call('queue:work', ['connection' => 'database', '--max-jobs' => 2, '--max-time' => 20, '--memory' => 4096, '--sleep' => 0, '--tries' => 1]);

        $this->assertSame([true, true, false, false], CheckPermissionJob::$seen);
    }

    /** The rows and a new token, as another process leaves them */
    public static function revokeFromAnotherProcess(string $userId): void
    {
        DB::table('user_role')->where('user_id', $userId)->delete();
        Cache::forever('authorization_cache_version_user_'.$userId, bin2hex(random_bytes(16)));
    }

    private function startAnotherRequest(): void
    {
        $this->app->forgetScopedInstances();
    }

    private function holder(): UserModel
    {
        $user = UserModel::factory()->create();
        $user->roles()->attach($this->roleWithPermission()->id);

        return $user;
    }

    private function roleWithPermission(): RoleModel
    {
        [$resource, $action] = explode('.', self::PERMISSION, 2);
        $role = RoleModel::query()->create(['name' => 'role-'.uniqid(), 'display_name' => 'Tester']);
        $permission = PermissionModel::query()->firstOrCreate(['key' => self::PERMISSION], ['label' => self::PERMISSION, 'resource' => $resource, 'action' => $action]);
        $role->permissions()->attach($permission->id);

        return $role;
    }

    private function cacheReadsDuring(Closure $check): int
    {
        $reads = 0;
        Event::listen(RetrievingKey::class, static function () use (&$reads): void {
            $reads++;
        });

        $check();
        Event::forget(RetrievingKey::class);

        return $reads;
    }
}

final class CheckPermissionJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /** @var list<bool> */
    public static array $seen = [];

    public function __construct(
        private readonly string $userId,
        private readonly string $permission,
        private readonly bool $thenRevokedElsewhere = false,
    ) {}

    public function handle(AuthorizationServiceInterface $authorization): void
    {
        $user = UserModel::query()->findOrFail($this->userId);
        self::$seen[] = $authorization->can($user, $this->permission);

        if ($this->thenRevokedElsewhere) {
            AuthorizationLookupMemoryTest::revokeFromAnotherProcess($this->userId);
        }

        self::$seen[] = $authorization->can($user, $this->permission);
    }
}
