<?php

declare(strict_types=1);

namespace Tests\Integration\Modules;

use App\Application\Modules\Services\EnabledModulesResolverInterface;
use App\Application\PersonalData\Enums\PersonalDataReadOutcome;
use App\Application\PersonalData\Services\PersonalDataReaderInterface;
use App\Application\PersonalData\Services\PersonalDataSourceRegistryInterface;
use App\Domain\Modules\Entities\Module;
use App\Domain\Modules\Repositories\ModuleRepositoryInterface;
use App\Domain\Modules\ValueObjects\ModuleName;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\ModuleModel;
use App\Modules\ModuleLoader;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\File;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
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

    /**
     * @return iterable<string, array{string}>
     */
    public static function waysToBreak(): iterable
    {
        yield 'its provider throws while it registers' => ['register'];
        yield 'its personal data hook throws' => ['hook'];
        yield 'its provider class is missing' => ['missing'];
    }

    #[DataProvider('waysToBreak')]
    public function test_an_enabled_module_that_did_not_load_fails_every_call_by_name(string $break): void
    {
        $this->writeModule(withSources: true, break: $break);
        $resolver = Mockery::mock(EnabledModulesResolverInterface::class);
        $resolver->shouldReceive('modules')->andReturn([$this->module()]);
        $resolver->shouldReceive('rejected')->andReturn([]);
        $this->app->instance(EnabledModulesResolverInterface::class, $resolver);
        $this->app->forgetInstance(ModuleLoader::class);
        $this->app->forgetScopedInstances();

        // Logs and goes on, as on a site
        $this->app->make(ModuleLoader::class)->boot();

        $reader = $this->app->make(PersonalDataReaderInterface::class);
        $subject = PersonalDataSubject::forEmail('guest@example.org');

        $this->assertSame(['personal-data-boot'], $reader->describe()->failedSources);
        $this->assertSame(['personal-data-boot'], $reader->exportFor($subject)->failedSources);
        $this->assertSame(['personal-data-boot'], $reader->eraseFor($subject)->failedSources);
        $this->assertSame(PersonalDataReadOutcome::Failed, $reader->exportFrom('core.account', $subject)->outcome);
    }

    public function test_a_loaded_module_blocks_nothing(): void
    {
        $this->writeModule(withSources: true);
        $resolver = Mockery::mock(EnabledModulesResolverInterface::class);
        $resolver->shouldReceive('modules')->andReturn([$this->module()]);
        $resolver->shouldReceive('rejected')->andReturn([]);
        $this->app->instance(EnabledModulesResolverInterface::class, $resolver);
        $this->app->forgetInstance(ModuleLoader::class);
        $this->app->forgetScopedInstances();

        $this->app->make(ModuleLoader::class)->boot();

        $result = $this->app->make(PersonalDataReaderInterface::class)->describe();
        $this->assertTrue($result->isRead());
        $this->assertSame([], $result->inactiveModules);
    }

    private function module(): Module
    {
        $module = $this->app->make(ModuleRepositoryInterface::class)->findByName(ModuleName::fromString('personal-data-boot'));
        $this->assertNotNull($module);

        return $module;
    }

    private function writeModule(bool $withSources, ?string $break = null): void
    {
        File::ensureDirectoryExists($this->modulesPath.'/personal-data-boot/src');

        $hook = $withSources ? <<<'PHP'

    public function registerPersonalDataSources(): array
    {
        return [ParticipantsPersonalDataSource::class];
    }
PHP : '';

        $hook = match ($break) {
            'register' => $hook.<<<'PHP'


    public function register(): void
    {
        throw new \RuntimeException('The module could not boot.');
    }
PHP,
            'hook' => str_replace('return [ParticipantsPersonalDataSource::class];', "throw new \\RuntimeException('No sources today.');", $hook),
            default => $hook,
        };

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
            'provider' => $break === 'missing' ? 'GoneServiceProvider' : 'PersonalDataBootServiceProvider',
            'installed_at' => now(),
        ]);
    }
}
