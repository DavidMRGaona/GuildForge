<?php

declare(strict_types=1);

namespace Tests\Integration\Modules;

use App\Application\PeriodActivities\Enums\PeriodActivitiesOutcome;
use App\Application\PeriodActivities\Services\PeriodActivitiesInterface;
use App\Application\PeriodActivities\Services\PeriodActivitySourceRegistryInterface;
use App\Domain\Modules\Entities\Module;
use App\Domain\Modules\Repositories\ModuleRepositoryInterface;
use App\Domain\Modules\ValueObjects\ModuleName;
use App\Domain\PeriodActivities\ValueObjects\ActivityPeriod;
use App\Infrastructure\Persistence\Eloquent\Models\ModuleModel;
use App\Modules\ModuleLoader;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\TestCase;

/** Booting a module registers its period activity sources under its name (core#1021), also when it breaks later on */
final class ModuleLoaderPeriodActivitySourcesTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string MODULE = 'period-boot';

    private const string TYPE = self::MODULE.'.session';

    private string $modulesPath;

    private string $namespace;

    protected function setUp(): void
    {
        parent::setUp();

        // Unique namespace per test: provider classes cannot be unloaded between tests
        $this->namespace = 'Modules\\PeriodBoot'.str_replace('.', '', uniqid('S', true));
        $this->modulesPath = sys_get_temp_dir().'/gf-period-boot-'.bin2hex(random_bytes(8));
        config(['modules.path' => $this->modulesPath]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->modulesPath);
        parent::tearDown();
    }

    public function test_booting_a_module_registers_its_sources_and_the_core_reads_them(): void
    {
        $this->writeModule('return [SessionSource::class];');

        $this->app->make(ModuleLoader::class)->bootModule($this->module());

        $this->assertSame(PeriodActivitiesOutcome::Read, $this->outcome());
    }

    public function test_a_module_without_sources_registers_none(): void
    {
        $before = $this->app->make(PeriodActivitySourceRegistryInterface::class)->all();
        $this->writeModule('return parent::registerPeriodActivitySources();');

        $this->app->make(ModuleLoader::class)->bootModule($this->module());

        $this->assertSame($before, $this->app->make(PeriodActivitySourceRegistryInterface::class)->all());
        $this->assertSame(PeriodActivitiesOutcome::Missing, $this->outcome());
    }

    public function test_a_hook_that_throws_leaves_the_module_unavailable_and_running(): void
    {
        $this->writeModule('throw new \\RuntimeException("broken");');
        $loader = $this->app->make(ModuleLoader::class);

        $loader->bootModule($this->module());

        $this->assertTrue($loader->isLoaded(self::MODULE));
        $this->assertSame(PeriodActivitiesOutcome::Failed, $this->outcome());
    }

    public function test_a_module_that_breaks_while_it_boots_never_passes_for_one_without_sources(): void
    {
        $this->writeModule('return [SessionSource::class];', register: 'throw new \\RuntimeException("broken");');

        try {
            $this->app->make(ModuleLoader::class)->bootModule($this->module());
            $this->fail('The module breaks.');
        } catch (RuntimeException) {
            $this->assertNotSame(PeriodActivitiesOutcome::Missing, $this->outcome());
        }
    }

    private function outcome(): PeriodActivitiesOutcome
    {
        $year = new ActivityPeriod(new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2027-01-01'));

        return $this->app->make(PeriodActivitiesInterface::class)->activities($year)->outcomeOf(self::TYPE);
    }

    private function module(): Module
    {
        $module = $this->app->make(ModuleRepositoryInterface::class)->findByName(ModuleName::fromString(self::MODULE));
        $this->assertNotNull($module);

        return $module;
    }

    private function writeModule(string $hook, string $register = ''): void
    {
        $source = $this->modulesPath.'/'.self::MODULE.'/src';
        File::ensureDirectoryExists($source);
        $name = self::MODULE;
        $type = self::TYPE;

        File::put($source.'/PeriodBootServiceProvider.php', <<<PHP
<?php

namespace {$this->namespace};

use App\\Modules\\ModuleServiceProvider;

class PeriodBootServiceProvider extends ModuleServiceProvider
{
    public function moduleName(): string
    {
        return '{$name}';
    }

    public function register(): void
    {
        {$register}
    }

    public function registerPeriodActivitySources(): array
    {
        {$hook}
    }
}
PHP);

        File::put($source.'/SessionSource.php', <<<PHP
<?php

namespace {$this->namespace};

use Tests\\Support\\PeriodActivities\\FakePeriodActivitySource;

class SessionSource extends FakePeriodActivitySource
{
    public function __construct()
    {
        parent::__construct('{$type}');
    }
}
PHP);

        ModuleModel::factory()->enabled()->create([
            'name' => self::MODULE,
            'path' => $this->modulesPath.'/'.self::MODULE,
            'namespace' => $this->namespace,
            'provider' => 'PeriodBootServiceProvider',
            'installed_at' => now(),
        ]);
    }
}
