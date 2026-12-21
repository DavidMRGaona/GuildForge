<?php

declare(strict_types=1);

namespace Tests\Integration\Modules;

use App\Application\Association\Fees\Contracts\FeeScheduleProviderInterface;
use App\Application\Association\Fees\Services\FeeScheduleInterface;
use App\Application\Modules\Services\SingleProviderRegistryInterface;
use App\Domain\Modules\Entities\Module;
use App\Domain\Modules\Repositories\ModuleRepositoryInterface;
use App\Domain\Modules\ValueObjects\ModuleName;
use App\Infrastructure\Association\Fees\FeeScheduleReader;
use App\Infrastructure\Modules\SingleProviders\SingleProvider;
use App\Infrastructure\Persistence\Eloquent\Models\ModuleModel;
use App\Infrastructure\Support\DailyWarnings;
use App\Modules\ModuleLoader;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\TestCase;

/** Booting a module registers the single-provider contracts it offers (core#1018) */
final class ModuleLoaderSingleProvidersBootTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string MODULE = 'fees-boot';

    private string $modulesPath;

    private string $namespace;

    protected function setUp(): void
    {
        parent::setUp();

        // Unique namespace per test: provider classes cannot be unloaded between tests
        $this->namespace = 'Modules\\FeesBoot'.str_replace('.', '', uniqid('S', true));
        $this->modulesPath = sys_get_temp_dir().'/gf-fees-boot-'.bin2hex(random_bytes(8));
        config(['modules.path' => $this->modulesPath]);
        $this->app->make(SingleProviderRegistryInterface::class)->clear();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->modulesPath);
        parent::tearDown();
    }

    public function test_booting_a_module_registers_its_fee_schedule_provider_and_the_core_reads_it(): void
    {
        $this->writeModule(offersFees: true);

        $this->app->make(ModuleLoader::class)->bootModule($this->module());

        $this->assertSame(
            [self::MODULE => $this->namespace.'\\FeesBootFeeProvider'],
            $this->app->make(SingleProviderRegistryInterface::class)->registrationsOf(FeeScheduleProviderInterface::class),
        );

        $result = $this->app->make(FeeScheduleInterface::class)->currentFees();
        $this->assertTrue($result->isRead());
        $this->assertSame('Cuota anual', $result->fees[0]->label);
    }

    public function test_a_module_without_the_hook_offers_nothing(): void
    {
        $this->writeModule(offersFees: false);

        $this->app->make(ModuleLoader::class)->bootModule($this->module());

        $this->assertFalse($this->feeProvider()->isOffered());
    }

    public function test_a_module_whose_boot_fails_after_it_is_built_still_offers_the_contract(): void
    {
        $this->writeModule(offersFees: true, registerThrows: true);

        // ModuleLoader::boot() logs and skips a module that throws here
        try {
            $this->app->make(ModuleLoader::class)->bootModule($this->module());
            $this->fail('The module was expected to fail while booting.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The module could not boot.', $exception->getMessage());
        }

        $provider = $this->feeProvider();
        $this->assertTrue($provider->isOffered());
        // Its classes still load, so the provider works here; a broken one would be warned
        $this->assertNotNull($provider->resolve());
    }

    /**
     * @return SingleProvider<FeeScheduleProviderInterface>
     */
    private function feeProvider(): SingleProvider
    {
        return new SingleProvider(
            FeeScheduleProviderInterface::class,
            $this->app->make(SingleProviderRegistryInterface::class),
            $this->app,
            new DailyWarnings(FeeScheduleReader::WARNING_PREFIX, static fn (): Repository => new Repository(new ArrayStore)),
            FeeScheduleReader::WARNING_MESSAGE,
        );
    }

    private function module(): Module
    {
        $module = $this->app->make(ModuleRepositoryInterface::class)->findByName(ModuleName::fromString(self::MODULE));
        $this->assertNotNull($module);

        return $module;
    }

    private function writeModule(bool $offersFees, bool $registerThrows = false): void
    {
        File::ensureDirectoryExists($this->modulesPath.'/'.self::MODULE.'/src');

        $hook = $offersFees ? <<<'PHP'

    public function registerFeeScheduleProvider(): ?string
    {
        return FeesBootFeeProvider::class;
    }
PHP : '';

        $register = $registerThrows ? <<<'PHP'

    public function register(): void
    {
        throw new \RuntimeException('The module could not boot.');
    }
PHP : '';

        File::put($this->modulesPath.'/'.self::MODULE.'/src/FeesBootServiceProvider.php', <<<PHP
<?php

namespace {$this->namespace};

use App\\Modules\\ModuleServiceProvider;

class FeesBootServiceProvider extends ModuleServiceProvider
{
    public function moduleName(): string
    {
        return 'fees-boot';
    }
{$hook}
{$register}
}
PHP);

        File::put($this->modulesPath.'/'.self::MODULE.'/src/FeesBootFeeProvider.php', <<<PHP
<?php

namespace {$this->namespace};

use App\\Application\\Association\\Fees\\Contracts\\FeeScheduleProviderInterface;
use App\\Application\\Association\\Fees\\DTOs\\CurrentFeeDTO;
use App\\Domain\\Association\\Fees\\FeePeriod;

class FeesBootFeeProvider implements FeeScheduleProviderInterface
{
    public function currentFees(): array
    {
        return [new CurrentFeeDTO('Cuota anual', 3000, 'EUR', FeePeriod::CalendarYear)];
    }
}
PHP);

        ModuleModel::factory()->enabled()->create([
            'name' => self::MODULE,
            'path' => $this->modulesPath.'/'.self::MODULE,
            'namespace' => $this->namespace,
            'provider' => 'FeesBootServiceProvider',
            'installed_at' => now(),
        ]);
    }
}
