<?php

declare(strict_types=1);

namespace Tests\Integration\Modules;

use App\Application\Modules\Services\EnabledModulesResolverInterface;
use App\Application\PeriodSources\Services\PeriodSourceRegistryInterface;
use App\Domain\Modules\Entities\Module;
use App\Domain\Modules\Enums\ModuleStatus;
use App\Domain\Modules\Repositories\ModuleRepositoryInterface;
use App\Domain\Modules\ValueObjects\ModuleName;
use App\Domain\PeriodActivities\ValueObjects\ActivityPeriod;
use App\Infrastructure\Persistence\Eloquent\Models\ModuleModel;
use App\Modules\ModuleLoader;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\File;
use Mockery;
use RuntimeException;
use Tests\TestCase;

/**
 * Booting a module registers the period sources its hook gives under its name, also when it breaks
 * later on. The same for every period contract: each one has a test that names its hook.
 */
abstract class ModuleLoaderPeriodSourcesTestCase extends TestCase
{
    use LazilyRefreshDatabase;

    protected const string MODULE = 'period-boot';

    protected const string TYPE = self::MODULE.'.session';

    private string $modulesPath;

    private string $namespace;

    /** The hook of ModuleServiceProvider that gives the sources */
    abstract protected function hook(): string;

    /** @return class-string a source for tests whose constructor takes its type first */
    abstract protected function fakeSource(): string;

    abstract protected function registry(): PeriodSourceRegistryInterface;

    /** The `value` of the outcome of the type the module offers */
    abstract protected function outcomeOf(string $type, ActivityPeriod $period): string;

    /** @return list<string> */
    abstract protected function inactiveModules(ActivityPeriod $period): array;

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

        $this->assertSame('read', $this->outcome());
    }

    public function test_a_module_without_sources_registers_none(): void
    {
        $before = $this->registry()->all();
        $this->writeModule('return parent::'.$this->hook().'();');

        $this->app->make(ModuleLoader::class)->bootModule($this->module());

        $this->assertSame($before, $this->registry()->all());
        $this->assertSame('missing', $this->outcome());
    }

    public function test_a_hook_that_throws_leaves_the_module_unavailable_and_running(): void
    {
        $this->writeModule('throw new \\RuntimeException("broken");');
        $loader = $this->app->make(ModuleLoader::class);

        $loader->bootModule($this->module());

        $this->assertTrue($loader->isLoaded(self::MODULE));
        $this->assertSame('failed', $this->outcome());
    }

    public function test_a_module_that_breaks_while_it_boots_never_passes_for_one_without_sources(): void
    {
        $this->writeModule('return [SessionSource::class];', register: 'throw new \\RuntimeException("broken");');

        try {
            $this->app->make(ModuleLoader::class)->bootModule($this->module());
            $this->fail('The module breaks.');
        } catch (RuntimeException $exception) {
            $this->assertSame('broken', $exception->getMessage());
        }

        $this->assertSame('read', $this->outcome());
    }

    /** A provider whose constructor throws never gets to its hook */
    public function test_an_enabled_module_that_could_not_be_built_is_failed_not_missing(): void
    {
        $this->writeModule('return [SessionSource::class];', constructor: 'throw new \\RuntimeException("broken");');
        // The module written here has no manifest; compatibility is checked elsewhere
        $resolver = Mockery::mock(EnabledModulesResolverInterface::class);
        $resolver->shouldReceive('rejected')->andReturn([]);
        $this->app->instance(EnabledModulesResolverInterface::class, $resolver);
        $loader = $this->app->make(ModuleLoader::class);

        try {
            $loader->bootModule($this->module());
            $this->fail('The module breaks.');
        } catch (RuntimeException $exception) {
            $this->assertSame('broken', $exception->getMessage());
        }

        $this->assertSame('failed', $this->outcome());
    }

    public function test_a_disabled_module_is_missing(): void
    {
        $this->writeModule('return [SessionSource::class];');
        ModuleModel::query()->where('name', self::MODULE)->update(['status' => ModuleStatus::Disabled]);

        $this->assertSame('missing', $this->outcome());
        $this->assertSame([self::MODULE], $this->inactiveModules($this->period()));
    }

    private function outcome(): string
    {
        return $this->outcomeOf(self::TYPE, $this->period());
    }

    private function period(): ActivityPeriod
    {
        return new ActivityPeriod(new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2027-01-01'));
    }

    private function module(): Module
    {
        $module = $this->app->make(ModuleRepositoryInterface::class)->findByName(ModuleName::fromString(self::MODULE));
        $this->assertNotNull($module);

        return $module;
    }

    private function writeModule(string $hook, string $register = '', string $constructor = ''): void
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
    public function __construct(\$app)
    {
        {$constructor}
        parent::__construct(\$app);
    }

    public function moduleName(): string
    {
        return '{$name}';
    }

    public function register(): void
    {
        {$register}
    }

    public function {$this->hook()}(): array
    {
        {$hook}
    }
}
PHP);

        File::put($source.'/SessionSource.php', <<<PHP
<?php

namespace {$this->namespace};

class SessionSource extends \\{$this->fakeSource()}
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
