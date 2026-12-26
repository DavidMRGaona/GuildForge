<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Association\Grants;

use App\Application\Association\Grants\Contracts\ReceivedGrantsProviderInterface;
use App\Application\Association\Grants\DTOs\ReceivedGrantDTO;
use App\Application\Association\Grants\DTOs\ReceivedGrantsResultDTO;
use App\Application\Association\Grants\Enums\ReceivedGrantsOutcome;
use App\Application\Association\Grants\Services\ReceivedGrantsInterface;
use App\Application\Modules\DTOs\ModulesNotRunningDTO;
use App\Application\Modules\Services\EnabledModulesResolverInterface;
use App\Application\Modules\Services\InactiveModulesInterface;
use App\Application\Modules\Services\SingleProviderRegistryInterface;
use App\Domain\Association\Grants\Exceptions\InvalidReceivedGrantException;
use App\Infrastructure\Association\Grants\ReceivedGrantsReader;
use App\Infrastructure\Modules\SingleProviders\SingleProvider;
use App\Infrastructure\Modules\SingleProviders\SingleProviderRegistry;
use App\Infrastructure\Modules\SingleProviders\UnreadableProviderHook;
use App\Infrastructure\Persistence\Eloquent\Models\ModuleModel;
use App\Infrastructure\Support\DailyWarnings;
use Closure;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Log;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;
use Tests\Support\Association\Grants\FakeReceivedGrantsProvider;
use Tests\Support\Association\Grants\FakesReceivedGrants;
use Tests\TestCase;
use TypeError;

final class ReceivedGrantsReaderTest extends TestCase
{
    use FakesReceivedGrants;
    use LazilyRefreshDatabase;

    private SingleProviderRegistry $registry;

    private Repository $cache;

    private MockInterface $log;

    /** @var Closure(): ModulesNotRunningDTO What the installed modules answer when the reader asks about them */
    private Closure $modulesNotRunning;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registry = new SingleProviderRegistry;
        $this->cache = new Repository(new ArrayStore);
        $this->log = Log::spy();
        $this->modulesNotRunning = static fn (): ModulesNotRunningDTO => new ModulesNotRunningDTO([], []);
    }

    public function test_the_reader_is_bound_once_per_request_or_job(): void
    {
        $reader = $this->app->make(ReceivedGrantsInterface::class);

        $this->assertSame($reader, $this->app->make(ReceivedGrantsInterface::class));
        $this->app->forgetScopedInstances();
        $this->assertNotSame($reader, $this->app->make(ReceivedGrantsInterface::class));
    }

    public function test_the_providers_grants_are_read_with_the_module_that_answers(): void
    {
        $grants = [self::grant('grant-2'), self::grant('grant-1')];
        $provider = $this->offer(new FakeReceivedGrantsProvider($grants));

        $result = $this->read();

        $this->assertSame(ReceivedGrantsOutcome::Read, $result->outcome);
        $this->assertTrue($result->isRead());
        $this->assertSame('treasury', $result->module);
        $this->assertSame($grants, $result->grants);
        $this->assertSame($grants[1], $result->find('grant-1'));
        $this->assertNull($result->find('grant-3'));
        $this->assertSame(1, $provider->calls);
    }

    /** Null says that it is not awarded any more: an id written another way must never say so */
    public function test_a_uuid_is_found_however_it_is_written(): void
    {
        $grant = self::grant('0193c1f0-0000-7000-8000-00000000abcd');
        $this->offer(new FakeReceivedGrantsProvider([$grant]));

        $result = $this->read();

        $this->assertSame($grant, $result->find('0193C1F0-0000-7000-8000-00000000ABCD'));
        $this->assertNull($result->find('not a stable id'));
    }

    public function test_a_provider_without_grants_is_read_as_none(): void
    {
        $this->offer(new FakeReceivedGrantsProvider);

        $result = $this->read();

        $this->assertTrue($result->isRead());
        $this->assertSame([], $result->grants);
    }

    public function test_without_a_module_that_keeps_them_nobody_offers_them_and_nothing_is_warned(): void
    {
        $this->modulesNotRunning = static fn (): ModulesNotRunningDTO => new ModulesNotRunningDTO(inactive: ['treasury'], broken: []);

        $result = $this->read();

        $this->assertSame(ReceivedGrantsOutcome::NotOffered, $result->outcome);
        $this->assertFalse($result->isRead());
        $this->assertNull($result->module);
        $this->assertSame([], $result->grants);
        $this->log->shouldNotHaveReceived('warning');
    }

    /** Enabled and compatible, but not loaded: it may be the one that keeps them, and nobody can tell */
    public function test_with_a_broken_module_the_grants_are_unavailable_never_not_offered(): void
    {
        $this->modulesNotRunning = static fn (): ModulesNotRunningDTO => new ModulesNotRunningDTO(inactive: [], broken: ['treasury']);

        $this->assertUnavailable();
        $this->assertWarned(['contract' => ReceivedGrantsProviderInterface::class, 'module' => 'treasury', 'reason' => 'module_not_loaded']);
    }

    public function test_when_the_modules_cannot_be_read_the_grants_are_unavailable(): void
    {
        $this->modulesNotRunning = static fn (): ModulesNotRunningDTO => throw new RuntimeException('secret@example.org');

        $this->assertUnavailable();
        $this->assertWarned(['contract' => ReceivedGrantsProviderInterface::class, 'reason' => 'modules_unreadable', 'exception' => RuntimeException::class]);
    }

    public function test_a_provider_that_answers_does_not_depend_on_other_modules(): void
    {
        $this->modulesNotRunning = static fn (): ModulesNotRunningDTO => throw new RuntimeException('down');
        $this->offer(new FakeReceivedGrantsProvider([self::grant('grant-1')]));

        $this->assertTrue($this->read()->isRead());
    }

    public function test_two_providers_leave_the_grants_unavailable_without_asking_either(): void
    {
        $provider = $this->offer(new FakeReceivedGrantsProvider([self::grant('grant-1')]));
        $this->registry->register(ReceivedGrantsProviderInterface::class, FakeReceivedGrantsProvider::class, 'other-module');

        $this->assertUnavailable();
        $this->assertSame(0, $provider->calls);
        $this->assertWarnedReason('several_providers');
    }

    public function test_a_provider_that_throws_is_warned_without_its_message(): void
    {
        $this->offer(new FakeReceivedGrantsProvider(failure: new RuntimeException('secret@example.org')));

        $this->assertUnavailable();
        $this->assertWarned([
            'contract' => ReceivedGrantsProviderInterface::class,
            'provider' => FakeReceivedGrantsProvider::class,
            'module' => 'treasury',
            'reason' => 'threw',
            'exception' => RuntimeException::class,
        ]);
    }

    /**
     * @param  Closure(): mixed  $answer
     * @param  array<string, string>  $told  the rest of the warning: enough to find the grant to mend, never its texts or amounts
     */
    #[DataProvider('brokenAnswers')]
    public function test_an_answer_that_breaks_the_contract_is_refused_whole(Closure $answer, array $told): void
    {
        $this->app->bind(FakeReceivedGrantsProvider::class, static fn (): FakeReceivedGrantsProvider => new class($answer) extends FakeReceivedGrantsProvider
        {
            /**
             * @param  Closure(): mixed  $answer
             */
            public function __construct(private readonly Closure $answer)
            {
                parent::__construct();
            }

            public function receivedGrants(): array
            {
                return ($this->answer)();
            }
        });
        $this->registry->register(ReceivedGrantsProviderInterface::class, FakeReceivedGrantsProvider::class, 'treasury');

        $this->assertUnavailable();
        $this->assertWarned([
            'contract' => ReceivedGrantsProviderInterface::class,
            'provider' => FakeReceivedGrantsProvider::class,
            'module' => 'treasury',
            ...$told,
        ]);
    }

    /**
     * @return iterable<string, array{Closure(): mixed, array<string, string>}>
     */
    public static function brokenAnswers(): iterable
    {
        yield 'a grant that breaks a rule' => [
            static fn (): array => [self::grant('grant-1'), self::grant('grant-2', awarded: 0)],
            ['reason' => 'broke_contract', 'rule' => 'nothing_awarded', 'grant' => 'grant-2', 'exception' => InvalidReceivedGrantException::class],
        ];
        yield 'an id that may be a title' => [
            static fn (): array => [self::grant('Ayuda para Ana')],
            ['reason' => 'broke_contract', 'rule' => 'unstable_id', 'exception' => InvalidReceivedGrantException::class],
        ];
        yield 'a grant given the wrong types' => [
            /** @phpstan-ignore argument.type (what a careless provider could pass) */
            static fn (): array => [new ReceivedGrantDTO('grant-1', 'Ayuntamiento', 'Ayudas 2027', null, '2027-03-15', '3000,00', 0, 0)],
            ['reason' => 'broke_contract', 'exception' => TypeError::class],
        ];
        yield 'something other than grants' => [static fn (): array => [new stdClass], ['reason' => 'broke_contract']];
        yield 'grants keyed by their id' => [static fn (): array => ['grant-1' => self::grant('grant-1')], ['reason' => 'broke_contract']];
        yield 'one grant twice' => [static fn (): array => [self::grant('grant-1'), self::grant('grant-1')], ['reason' => 'repeated_id', 'grant' => 'grant-1']];
        yield 'a type error of its own' => [static fn (): array => throw new TypeError('Not of a grant'), ['reason' => 'threw', 'exception' => TypeError::class]];
    }

    #[DataProvider('unusableProviders')]
    public function test_a_provider_that_cannot_be_used_leaves_the_grants_unavailable(string $class, string $reason): void
    {
        $this->registry->register(ReceivedGrantsProviderInterface::class, $class, 'treasury');

        $this->assertUnavailable();
        $this->assertWarnedReason($reason);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unusableProviders(): iterable
    {
        yield 'a class that does not exist' => ['Modules\\Missing\\GrantsProvider', 'unbuildable'];
        yield 'a hook that threw' => [UnreadableProviderHook::class, 'unbuildable'];
        yield 'a class that is no provider' => [stdClass::class, 'not_a_provider'];
    }

    /** Once the first broken grant is mended, the next one is told the same day */
    public function test_each_broken_grant_is_warned_on_its_own_once_a_day(): void
    {
        $provider = $this->offer(new FakeReceivedGrantsProvider);
        foreach (['grant-1', 'grant-1', 'grant-2'] as $id) {
            $provider->grants = [self::grant($id), self::grant($id)];
            $this->read();
        }

        $this->log->shouldHaveReceived('warning')->twice();
    }

    public function test_a_failure_is_warned_once_a_day(): void
    {
        $this->offer(new FakeReceivedGrantsProvider(failure: new RuntimeException('down')));

        $this->read();
        $this->read();

        $this->log->shouldHaveReceived('warning')->once();
    }

    public function test_the_bound_reader_reads_the_fake_that_tests_put_in_place(): void
    {
        $this->app->make(SingleProviderRegistryInterface::class)
            ->register(ReceivedGrantsProviderInterface::class, 'Modules\\Earlier\\GrantsProvider', 'earlier-module');

        $provider = $this->fakeReceivedGrants([self::grant('grant-1')]);
        $result = $this->app->make(ReceivedGrantsInterface::class)->current();

        $this->assertTrue($result->isRead());
        $this->assertSame('treasury', $result->module);
        $this->assertSame(1, $provider->calls);

        $this->withoutReceivedGrants();
        $this->app->forgetScopedInstances();

        $this->assertSame(ReceivedGrantsOutcome::NotOffered, $this->app->make(ReceivedGrantsInterface::class)->current()->outcome);
    }

    /** As the site binds it, asking the modules it really has: enabled and compatible, and never loaded */
    public function test_the_bound_reader_does_not_take_a_module_that_did_not_load_for_none(): void
    {
        $this->withoutReceivedGrants();
        ModuleModel::factory()->enabled()->create(['name' => 'treasury', 'installed_at' => now()]);
        // It has no files here to check whether it is compatible
        $resolver = Mockery::mock(EnabledModulesResolverInterface::class);
        $resolver->shouldReceive('rejected')->andReturn([]);
        $this->app->instance(EnabledModulesResolverInterface::class, $resolver);

        $this->assertSame(ReceivedGrantsOutcome::Unavailable, $this->app->make(ReceivedGrantsInterface::class)->current()->outcome);
    }

    private static function grant(string $id, int $awarded = 300_000): ReceivedGrantDTO
    {
        return new ReceivedGrantDTO($id, 'Ayuntamiento', 'Ayudas a asociaciones 2027', null, '2027-03-15', $awarded, 0, 0);
    }

    private function offer(FakeReceivedGrantsProvider $provider): FakeReceivedGrantsProvider
    {
        $this->app->instance(FakeReceivedGrantsProvider::class, $provider);
        $this->registry->register(ReceivedGrantsProviderInterface::class, FakeReceivedGrantsProvider::class, 'treasury');

        return $provider;
    }

    private function assertUnavailable(): void
    {
        $result = $this->read();

        $this->assertSame(ReceivedGrantsOutcome::Unavailable, $result->outcome);
        $this->assertFalse($result->isRead());
        $this->assertNull($result->module);
        $this->assertSame([], $result->grants);
    }

    private function assertWarnedReason(string $reason): void
    {
        $this->log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['reason'] === $reason,
        );
    }

    /**
     * @param  array<string, string>  $expected
     */
    private function assertWarned(array $expected): void
    {
        $this->log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $message === ReceivedGrantsReader::WARNING_MESSAGE && $context === $expected,
        );
    }

    private function read(): ReceivedGrantsResultDTO
    {
        $modules = new readonly class($this->modulesNotRunning) implements InactiveModulesInterface
        {
            /**
             * @param  Closure(): ModulesNotRunningDTO  $answer
             */
            public function __construct(private Closure $answer) {}

            public function read(): ModulesNotRunningDTO
            {
                return ($this->answer)();
            }

            public function names(): array
            {
                return $this->read()->inactive;
            }
        };
        $warnings = new DailyWarnings(ReceivedGrantsReader::WARNING_PREFIX, fn (): Repository => $this->cache);

        return (new ReceivedGrantsReader(
            new SingleProvider(ReceivedGrantsProviderInterface::class, $this->registry, $this->app, $warnings, ReceivedGrantsReader::WARNING_MESSAGE),
            $modules,
            $warnings,
        ))->current();
    }
}
