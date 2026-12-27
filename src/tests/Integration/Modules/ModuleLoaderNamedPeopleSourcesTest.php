<?php

declare(strict_types=1);

namespace Tests\Integration\Modules;

use App\Application\SiteNotifications\DTOs\NamedPeopleSourceRegistrationDTO;
use App\Application\SiteNotifications\Services\NamedPeopleCheckInterface;
use App\Application\SiteNotifications\Services\NamedPeopleSourceRegistryInterface;
use App\Domain\Modules\Repositories\ModuleRepositoryInterface;
use App\Domain\Modules\ValueObjects\ModuleName;
use App\Infrastructure\Persistence\Eloquent\Models\ModuleModel;
use App\Modules\ModuleLoader;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Support\SiteNotifications\ExampleGuestSource;
use Tests\TestCase;

/** Booting a module registers who says whether the people its notices name still are somebody (core#1216) */
final class ModuleLoaderNamedPeopleSourcesTest extends TestCase
{
    use LazilyRefreshDatabase;

    private string $modulesPath;

    private string $namespace;

    protected function setUp(): void
    {
        parent::setUp();

        // Unique namespace per test: provider classes cannot be unloaded between tests
        $this->namespace = 'Modules\\Example'.str_replace('.', '', uniqid('S', true));
        $this->modulesPath = sys_get_temp_dir().'/gf-named-people-'.bin2hex(random_bytes(8));
        config(['modules.path' => $this->modulesPath]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->modulesPath);
        parent::tearDown();
    }

    public function test_booting_a_module_registers_its_sources_under_its_name(): void
    {
        $registry = $this->boot('return [\\'.ExampleGuestSource::class.'::class];');

        $this->assertEquals([new NamedPeopleSourceRegistrationDTO(ExampleGuestSource::class, ExampleGuestSource::MODULE)], $registry->ofOwner(ExampleGuestSource::MODULE));
        $this->assertFalse($registry->isUnreadable(ExampleGuestSource::MODULE));
    }

    public function test_a_module_that_declares_nothing_is_never_asked_nor_told_of(): void
    {
        $registry = $this->boot('return parent::registerNamedPeopleSources();');

        $this->assertSame([], $registry->owners());
        $this->assertSame([], $this->app->make(NamedPeopleCheckInterface::class)->sweep()->failed);
    }

    public function test_a_hook_that_throws_leaves_the_module_running_and_is_told_of(): void
    {
        $registry = $this->boot('throw new \\RuntimeException("broken");');

        $this->assertTrue($this->app->make(ModuleLoader::class)->isLoaded(ExampleGuestSource::MODULE));
        $this->assertTrue($registry->isUnreadable(ExampleGuestSource::MODULE));
        $this->assertSame([ExampleGuestSource::MODULE], $this->app->make(NamedPeopleCheckInterface::class)->sweep()->failed);
    }

    private function boot(string $hook): NamedPeopleSourceRegistryInterface
    {
        $name = ExampleGuestSource::MODULE;
        $source = $this->modulesPath.'/'.$name.'/src';
        File::ensureDirectoryExists($source);
        File::put($source.'/ExampleServiceProvider.php', <<<PHP
<?php

namespace {$this->namespace};

use App\\Modules\\ModuleServiceProvider;

class ExampleServiceProvider extends ModuleServiceProvider
{
    public function moduleName(): string
    {
        return '{$name}';
    }

    public function registerNamedPeopleSources(): array
    {
        {$hook}
    }
}
PHP);
        ModuleModel::factory()->enabled()->create([
            'name' => $name,
            'path' => $this->modulesPath.'/'.$name,
            'namespace' => $this->namespace,
            'provider' => 'ExampleServiceProvider',
        ]);

        $module = $this->app->make(ModuleRepositoryInterface::class)->findByName(ModuleName::fromString($name));
        $this->assertNotNull($module);
        $this->app->make(ModuleLoader::class)->bootModule($module);

        return $this->app->make(NamedPeopleSourceRegistryInterface::class);
    }
}
