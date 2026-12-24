<?php

declare(strict_types=1);

namespace Tests\Integration\Modules;

use App\Application\AnnouncedContent\Enums\AnnouncedContentStatus;
use App\Application\AnnouncedContent\Services\AnnouncedContentInterface;
use App\Application\AnnouncedContent\Services\AnnouncedContentSourceRegistryInterface;
use App\Application\Modules\Services\EnabledModulesResolverInterface;
use App\Domain\Modules\Entities\Module;
use App\Domain\Modules\Enums\ModuleStatus;
use App\Domain\Modules\Repositories\ModuleRepositoryInterface;
use App\Domain\Modules\ValueObjects\ModuleName;
use App\Infrastructure\Persistence\Eloquent\Models\ModuleModel;
use App\Modules\ModuleLoader;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Mockery;
use RuntimeException;
use Tests\TestCase;

/** Booting a module registers its announced content sources under its name (core#1169), also when it breaks later on */
final class ModuleLoaderAnnouncedContentSourcesTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string MODULE = 'announced-boot';

    private const string TYPE = self::MODULE.'.thing';

    private const string ID = '7';

    private string $modulesPath;

    private string $namespace;

    protected function setUp(): void
    {
        parent::setUp();

        // Unique namespace per test: provider classes cannot be unloaded between tests
        $this->namespace = 'Modules\\AnnouncedBoot'.str_replace('.', '', uniqid('S', true));
        $this->modulesPath = sys_get_temp_dir().'/gf-announced-boot-'.bin2hex(random_bytes(8));
        config(['modules.path' => $this->modulesPath]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->modulesPath);
        parent::tearDown();
    }

    public function test_booting_a_module_registers_its_sources_and_the_core_reads_them(): void
    {
        $this->writeModule('return [ThingSource::class];');

        $this->app->make(ModuleLoader::class)->bootModule($this->module());

        $this->assertSame(AnnouncedContentStatus::Announceable, $this->outcome());
    }

    public function test_a_module_without_sources_registers_none(): void
    {
        $this->writeModule('return parent::registerAnnouncedContentSources();');
        // The module written here has no manifest: what is incompatible is checked elsewhere, and asking would warn a second time
        $resolver = Mockery::mock(EnabledModulesResolverInterface::class);
        $resolver->shouldReceive('rejected')->andReturn([]);
        $this->app->instance(EnabledModulesResolverInterface::class, $resolver);

        $this->app->make(ModuleLoader::class)->bootModule($this->module());

        $this->assertSame([], $this->app->make(AnnouncedContentSourceRegistryInterface::class)->ofOwner(self::MODULE));
        $log = Log::spy();
        $this->assertSame(AnnouncedContentStatus::Missing, $this->outcome());
        // It runs and sent a type it does not answer for: nothing of its would ever be announced
        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context === ['module' => self::MODULE, 'reason' => 'type_not_offered'],
        );
    }

    public function test_a_hook_that_throws_leaves_the_module_unavailable_and_running(): void
    {
        $this->writeModule('throw new \\RuntimeException("broken");');
        $loader = $this->app->make(ModuleLoader::class);

        $loader->bootModule($this->module());

        $this->assertTrue($loader->isLoaded(self::MODULE));
        $this->assertSame(AnnouncedContentStatus::Failed, $this->outcome());
    }

    public function test_a_module_that_breaks_while_it_boots_never_passes_for_one_without_sources(): void
    {
        $this->writeModule('return [ThingSource::class];', register: 'throw new \\RuntimeException("broken");');

        try {
            $this->app->make(ModuleLoader::class)->bootModule($this->module());
            $this->fail('The module breaks.');
        } catch (RuntimeException $exception) {
            $this->assertSame('broken', $exception->getMessage());
        }

        $this->assertSame(AnnouncedContentStatus::Announceable, $this->outcome());
    }

    /** A provider whose constructor throws never gets to its hook */
    public function test_an_enabled_module_that_could_not_be_built_is_failed_not_missing(): void
    {
        $this->writeModule('return [ThingSource::class];', constructor: 'throw new \\RuntimeException("broken");');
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

        $this->assertSame(AnnouncedContentStatus::Failed, $this->outcome());
    }

    public function test_a_disabled_module_is_missing(): void
    {
        $this->writeModule('return [ThingSource::class];');
        ModuleModel::query()->where('name', self::MODULE)->update(['status' => ModuleStatus::Disabled]);

        $log = Log::spy();

        $this->assertSame(AnnouncedContentStatus::Missing, $this->outcome());
        $log->shouldNotHaveReceived('warning');
    }

    private function outcome(): AnnouncedContentStatus
    {
        return $this->app->make(AnnouncedContentInterface::class)->statusOf(self::TYPE, self::ID, 'https://example.test/x');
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
        $id = self::ID;

        File::put($source.'/AnnouncedBootServiceProvider.php', <<<PHP
<?php

namespace {$this->namespace};

use App\\Modules\\ModuleServiceProvider;

class AnnouncedBootServiceProvider extends ModuleServiceProvider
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

    public function registerAnnouncedContentSources(): array
    {
        {$hook}
    }
}
PHP);

        File::put($source.'/ThingSource.php', <<<PHP
<?php

namespace {$this->namespace};

use Tests\\Support\\AnnouncedContent\\FakeAnnouncedContentSource;

class ThingSource extends FakeAnnouncedContentSource
{
    public function __construct()
    {
        parent::__construct('{$type}', ['{$id}']);
    }
}
PHP);

        ModuleModel::factory()->enabled()->create([
            'name' => self::MODULE,
            'path' => $this->modulesPath.'/'.self::MODULE,
            'namespace' => $this->namespace,
            'provider' => 'AnnouncedBootServiceProvider',
            'installed_at' => now(),
        ]);
    }
}
