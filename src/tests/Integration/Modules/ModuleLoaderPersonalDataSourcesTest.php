<?php

declare(strict_types=1);

namespace Tests\Integration\Modules;

use App\Application\PersonalData\Services\PersonalDataSourceRegistryInterface;
use App\Domain\Modules\Entities\Module;
use App\Domain\Modules\Repositories\ModuleRepositoryInterface;
use App\Domain\Modules\ValueObjects\ModuleName;
use App\Infrastructure\Persistence\Eloquent\Models\ModuleModel;
use App\Modules\ModuleLoader;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** Booting a module registers its personal data sources under its name (core#1055) */
final class ModuleLoaderPersonalDataSourcesTest extends TestCase
{
    use LazilyRefreshDatabase;

    private string $modulesPath;

    private string $namespace;

    protected function setUp(): void
    {
        parent::setUp();

        // Unique namespace per test: provider classes cannot be unloaded between tests
        $this->namespace = 'Modules\\PersonalDataBoot'.str_replace('.', '', uniqid('S', true));
        $this->modulesPath = sys_get_temp_dir().'/gf-personal-data-boot-'.bin2hex(random_bytes(8));
        config(['modules.path' => $this->modulesPath]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->modulesPath);
        parent::tearDown();
    }

    public function test_booting_a_module_registers_its_personal_data_sources_under_its_name(): void
    {
        $this->writeModule(withSources: true);

        $this->app->make(ModuleLoader::class)->bootModule($this->module());

        $registration = $this->app->make(PersonalDataSourceRegistryInterface::class)->find('personal-data-boot.participants');
        $this->assertNotNull($registration);
        $this->assertSame('personal-data-boot', $registration->module);
        $this->assertSame($this->namespace.'\\ParticipantsPersonalDataSource', $registration->class);
    }

    public function test_a_module_without_personal_data_sources_registers_none(): void
    {
        $this->writeModule(withSources: false);
        $before = $this->app->make(PersonalDataSourceRegistryInterface::class)->all();

        $this->app->make(ModuleLoader::class)->bootModule($this->module());

        $this->assertEquals($before, $this->app->make(PersonalDataSourceRegistryInterface::class)->all());
        $this->assertSame([], $this->app->make(PersonalDataSourceRegistryInterface::class)->unavailable());
    }

    private function module(): Module
    {
        $module = $this->app->make(ModuleRepositoryInterface::class)->findByName(ModuleName::fromString('personal-data-boot'));
        $this->assertNotNull($module);

        return $module;
    }

    private function writeModule(bool $withSources): void
    {
        File::ensureDirectoryExists($this->modulesPath.'/personal-data-boot/src');

        $hook = $withSources ? <<<'PHP'

    public function registerPersonalDataSources(): array
    {
        return [ParticipantsPersonalDataSource::class];
    }
PHP : '';

        File::put($this->modulesPath.'/personal-data-boot/src/PersonalDataBootServiceProvider.php', <<<PHP
<?php

namespace {$this->namespace};

use App\\Modules\\ModuleServiceProvider;

class PersonalDataBootServiceProvider extends ModuleServiceProvider
{
    public function moduleName(): string
    {
        return 'personal-data-boot';
    }
{$hook}
}
PHP);

        File::put($this->modulesPath.'/personal-data-boot/src/ParticipantsPersonalDataSource.php', <<<PHP
<?php

namespace {$this->namespace};

use Tests\\Support\\PersonalData\\FakePersonalDataSource;

class ParticipantsPersonalDataSource extends FakePersonalDataSource
{
    public function __construct()
    {
        parent::__construct('personal-data-boot.participants');
    }
}
PHP);

        ModuleModel::factory()->enabled()->create([
            'name' => 'personal-data-boot',
            'path' => $this->modulesPath.'/personal-data-boot',
            'namespace' => $this->namespace,
            'provider' => 'PersonalDataBootServiceProvider',
            'installed_at' => now(),
        ]);
    }
}
