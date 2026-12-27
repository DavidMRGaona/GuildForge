<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\Authorization;

use App\Application\Authorization\Contracts\AssociationMemberCountProviderInterface;
use App\Application\Authorization\Services\MembersRegisterMemoryInterface;
use App\Application\Modules\Services\EnabledModulesResolverInterface;
use App\Application\Modules\Services\ModuleManagerServiceInterface;
use App\Application\Modules\Services\SingleProviderRegistryInterface;
use App\Domain\Modules\ValueObjects\ModuleName;
use App\Infrastructure\Authorization\Services\MembersRegisterMemory;
use App\Infrastructure\Persistence\Eloquent\Models\ModuleModel;
use App\Infrastructure\Persistence\Eloquent\Models\SettingModel;
use App\Modules\ModuleLoader;
use Closure;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Authorization\FakeAssociationMemberHistoryProvider;
use Tests\Support\Authorization\FakesAssociationMemberHistoryProvider;
use Tests\Support\Modules\WritesModuleFiles;
use Tests\TestCase;

/**
 * The site remembers that a module kept a members register, so that its absence is not taken for a site that
 * never had one (core#1260).
 */
final class MembersRegisterMemoryTest extends TestCase
{
    use FakesAssociationMemberHistoryProvider;
    use LazilyRefreshDatabase;
    use WritesModuleFiles;

    private const string ACTOR = '0197a000-0000-7000-8000-000000000001';

    private const string OFFERS = 'public function registerAssociationMemberHistoryProvider(): ?string { return \\'.FakeAssociationMemberHistoryProvider::class.'::class; }';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->deleteWrittenModules();

        parent::tearDown();
    }

    public function test_a_site_that_never_had_one_misses_nothing(): void
    {
        $this->memory()->remember();

        $this->assertFalse($this->memory()->isMissing());
        $this->assertSame(0, $this->rows());
    }

    /**
     * @return iterable<string, array{Closure(self, ModuleModel): void}>
     */
    public static function waysToStop(): iterable
    {
        yield 'disabled' => [static function (self $test): void {
            $test->manager()->disable(new ModuleName('members'));
        }];
        yield 'uninstalled' => [static function (self $test): void {
            $test->manager()->disable(new ModuleName('members'));
            $test->manager()->uninstall(new ModuleName('members'));
        }];
        yield 'not compatible with this version' => [static function (self $test, ModuleModel $module): void {
            $manifest = json_decode((string) File::get($module->path.'/module.json'), true);
            File::put($module->path.'/module.json', json_encode([...$manifest, 'requires' => ['core' => '>=900.0']], JSON_THROW_ON_ERROR));
        }];
        yield 'enabled and not starting' => [static function (self $test, ModuleModel $module): void {
            $module->update(['provider' => 'GoneServiceProvider']);
        }];
    }

    /**
     * @param  Closure(self, ModuleModel): void  $stop
     */
    #[DataProvider('waysToStop')]
    public function test_it_misses_the_register_of_a_module_that_no_longer_runs(Closure $stop): void
    {
        $module = $this->installModuleOnDisk('members', self::OFFERS, enabled: true);
        $this->startAgain();
        $this->memory()->remember();
        $this->assertFalse($this->memory()->isMissing());

        $stop($this, $module);
        $this->startAgain();

        $this->assertTrue($this->memory()->isMissing());
        // Nor does another day forget it
        $this->memory()->remember();
        $this->assertTrue($this->memory()->isMissing());
    }

    public function test_once_back_nothing_is_missing(): void
    {
        $this->installModuleOnDisk('members', self::OFFERS, enabled: true);
        $this->startAgain();
        $this->memory()->remember();
        $this->manager()->disable(new ModuleName('members'));
        $this->startAgain();
        $this->assertTrue($this->memory()->isMissing());

        ModuleModel::query()->where('name', 'members')->update(['status' => 'enabled']);
        $this->startAgain();

        $this->assertFalse($this->memory()->isMissing());
    }

    public function test_a_register_that_only_counts_is_remembered_too(): void
    {
        $registry = $this->app->make(SingleProviderRegistryInterface::class);
        $registry->register(AssociationMemberCountProviderInterface::class, 'Modules\\Members\\Count', 'members');
        $this->memory()->remember();
        $this->assertFalse($this->memory()->isMissing());

        $registry->clear();

        $this->assertTrue($this->memory()->isMissing());
    }

    public function test_it_is_written_down_once(): void
    {
        $this->fakeAssociationMemberHistoryProvider();
        Carbon::setTestNow('2026-12-28 09:30:00');
        $this->memory()->remember();
        $first = SettingModel::query()->where('key', MembersRegisterMemory::SEEN_AT)->value('value');
        Carbon::setTestNow('2026-12-29 09:30:00');
        $this->memory()->remember();

        $this->assertSame(1, $this->rows());
        $this->assertSame($first, SettingModel::query()->where('key', MembersRegisterMemory::SEEN_AT)->value('value'));
        $this->assertSame(Carbon::parse('2026-12-28 09:30:00')->utc()->format('Y-m-d\TH:i:s\Z'), $first);
    }

    /** That the row is there says it, whatever it holds */
    public function test_a_row_nobody_can_read_still_counts(): void
    {
        SettingModel::query()->create(['key' => MembersRegisterMemory::SEEN_AT, 'value' => null]);

        $this->assertTrue($this->memory()->isMissing());
    }

    public function test_the_administration_says_that_there_is_none_any_more(): void
    {
        $log = Log::spy();
        $this->fakeAssociationMemberHistoryProvider();
        $this->memory()->remember();
        $this->withoutAssociationMemberHistoryProvider();

        $this->assertTrue($this->memory()->retire(self::ACTOR));

        $this->assertFalse($this->memory()->isMissing());
        $this->assertSame(0, $this->rows());
        $log->shouldHaveReceived('info')->once()->withArgs(static fn (string $message, array $context): bool => $context === ['actor_id' => self::ACTOR]);

        // Until a module keeps one again
        $this->fakeAssociationMemberHistoryProvider();
        $this->memory()->remember();
        $this->withoutAssociationMemberHistoryProvider();
        $this->assertTrue($this->memory()->isMissing());
    }

    public function test_said_twice_at_once_both_are_told_that_it_is_done_and_it_is_logged_once(): void
    {
        $log = Log::spy();
        SettingModel::query()->create(['key' => MembersRegisterMemory::SEEN_AT, 'value' => '2026-12-28T08:30:00Z']);

        $this->assertTrue($this->memory()->retire(self::ACTOR));
        $this->assertTrue($this->memory()->retire(self::ACTOR), 'It did not come back: somebody else had just said it');

        $log->shouldHaveReceived('info')->once();
    }

    public function test_nothing_is_forgotten_while_a_module_offers_it(): void
    {
        $this->fakeAssociationMemberHistoryProvider();
        $this->memory()->remember();

        $this->assertFalse($this->memory()->retire(self::ACTOR));

        $this->assertSame(1, $this->rows());
    }

    /** What another process would see: the modules that start now, and nothing of before */
    private function startAgain(): void
    {
        $this->app->make(SingleProviderRegistryInterface::class)->clear();
        $this->app->make(EnabledModulesResolverInterface::class)->reset();
        $this->app->forgetInstance(ModuleLoader::class);
        $this->app->make(ModuleLoader::class)->boot();
    }

    private function rows(): int
    {
        return SettingModel::query()->where('key', MembersRegisterMemory::SEEN_AT)->count();
    }

    private function manager(): ModuleManagerServiceInterface
    {
        return $this->app->make(ModuleManagerServiceInterface::class);
    }

    private function memory(): MembersRegisterMemoryInterface
    {
        return $this->app->make(MembersRegisterMemoryInterface::class);
    }
}
