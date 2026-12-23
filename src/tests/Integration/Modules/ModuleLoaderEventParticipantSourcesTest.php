<?php

declare(strict_types=1);

namespace Tests\Integration\Modules;

use App\Application\EventParticipants\DTOs\EventParticipantsResultDTO;
use App\Application\EventParticipants\Services\EventParticipantsInterface;
use App\Application\EventParticipants\Services\EventParticipantSourceRegistryInterface;
use App\Application\Modules\Services\EnabledModulesResolverInterface;
use App\Domain\Modules\Entities\Module;
use App\Domain\Modules\Enums\ModuleStatus;
use App\Domain\Modules\Repositories\ModuleRepositoryInterface;
use App\Domain\Modules\ValueObjects\ModuleName;
use App\Infrastructure\Persistence\Eloquent\Models\ModuleModel;
use App\Modules\ModuleLoader;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\File;
use Mockery;
use RuntimeException;
use Tests\TestCase;

/**
 * A module that should be running and is not never passes for one whose people did not take part
 * (core#1202), unless it said before breaking that it offers no participants.
 */
final class ModuleLoaderEventParticipantSourcesTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string MODULE = 'participants-boot';

    private const string EVENT = '01a24f6f-e672-7824-b992-333342ea5d39';

    private const string BREAKS = 'throw new \\RuntimeException("broken");';

    private const string OFFERS_ONE = 'return [TableSource::class];';

    private const string OFFERS_NONE = 'return parent::registerEventParticipantSources();';

    private string $modulesPath;

    private string $namespace;

    protected function setUp(): void
    {
        parent::setUp();

        // Unique namespace per test: provider classes cannot be unloaded between tests
        $this->namespace = 'Modules\\ParticipantsBoot'.str_replace('.', '', uniqid('S', true));
        $this->modulesPath = sys_get_temp_dir().'/gf-participants-boot-'.bin2hex(random_bytes(8));
        config(['modules.path' => $this->modulesPath]);

        // The module written here has no manifest; compatibility is checked elsewhere
        $resolver = Mockery::mock(EnabledModulesResolverInterface::class);
        $resolver->shouldReceive('rejected')->andReturn([]);
        $this->app->instance(EnabledModulesResolverInterface::class, $resolver);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->modulesPath);
        parent::tearDown();
    }

    public function test_the_people_of_a_running_module_are_read(): void
    {
        $this->writeModule(self::OFFERS_ONE);

        $this->app->make(ModuleLoader::class)->bootModule($this->module());

        $this->assertSame([true, 2], [$this->participants()->isRead(), $this->participants()->totalCount()]);
    }

    public function test_a_module_that_breaks_while_it_boots_fails_the_read(): void
    {
        $this->writeModule(self::OFFERS_ONE, register: self::BREAKS);

        $this->bootBroken();

        $this->assertFalse($this->participants()->isRead());
    }

    public function test_a_module_that_breaks_after_saying_it_offers_nobody_does_not_fail_the_read(): void
    {
        $this->writeModule(self::OFFERS_NONE, register: self::BREAKS);

        $this->bootBroken();

        $this->assertTrue($this->participants()->isRead());
    }

    /** Its hook was never read, so nobody can tell whether people take part through it */
    public function test_a_module_that_could_not_be_built_fails_the_read(): void
    {
        $this->writeModule(self::OFFERS_NONE, constructor: self::BREAKS);

        $this->bootBroken();

        $this->assertFalse($this->participants()->isRead());
    }

    public function test_a_module_whose_provider_is_missing_fails_the_read(): void
    {
        $this->writeModule(self::OFFERS_ONE);
        File::delete($this->modulesPath.'/'.self::MODULE.'/src/ParticipantsBootServiceProvider.php');

        $this->app->make(ModuleLoader::class)->bootModule($this->module());

        $this->assertFalse($this->participants()->isRead());
    }

    public function test_a_hook_that_throws_fails_the_read_and_leaves_the_module_running(): void
    {
        $this->writeModule(self::BREAKS);
        $loader = $this->app->make(ModuleLoader::class);

        $loader->bootModule($this->module());

        $this->assertTrue($loader->isLoaded(self::MODULE));
        $this->assertFalse($this->participants()->isRead());
    }

    /** It counts as loaded by then: its people are read, not lost with the hooks that come later */
    public function test_a_module_that_breaks_in_another_hook_keeps_its_people(): void
    {
        $this->writeModule(self::OFFERS_ONE, slots: self::BREAKS);

        $this->bootBroken();

        $this->assertSame([true, 2], [$this->participants()->isRead(), $this->participants()->totalCount()]);
    }

    public function test_a_module_turned_off_on_purpose_does_not_fail_the_read(): void
    {
        $this->writeModule(self::OFFERS_ONE);
        ModuleModel::query()->where('name', self::MODULE)->update(['status' => ModuleStatus::Disabled]);

        $this->assertTrue($this->participants()->isRead());
    }

    public function test_a_module_without_sources_registers_none(): void
    {
        $before = $this->app->make(EventParticipantSourceRegistryInterface::class)->all();
        $this->writeModule(self::OFFERS_NONE);

        $this->app->make(ModuleLoader::class)->bootModule($this->module());

        $this->assertSame($before, $this->app->make(EventParticipantSourceRegistryInterface::class)->all());
        $this->assertTrue($this->participants()->isRead());
    }

    private function bootBroken(): void
    {
        try {
            $this->app->make(ModuleLoader::class)->bootModule($this->module());
        } catch (RuntimeException) {
            return;
        }

        $this->fail('The module breaks.');
    }

    private function participants(): EventParticipantsResultDTO
    {
        return $this->app->make(EventParticipantsInterface::class)->participantsOf(self::EVENT);
    }

    private function module(): Module
    {
        $module = $this->app->make(ModuleRepositoryInterface::class)->findByName(ModuleName::fromString(self::MODULE));
        $this->assertNotNull($module);

        return $module;
    }

    private function writeModule(string $hook, string $register = '', string $constructor = '', string $slots = 'return [];'): void
    {
        $source = $this->modulesPath.'/'.self::MODULE.'/src';
        File::ensureDirectoryExists($source);
        $name = self::MODULE;
        $event = self::EVENT;

        File::put($source.'/ParticipantsBootServiceProvider.php', <<<PHP
<?php

namespace {$this->namespace};

use App\\Modules\\ModuleServiceProvider;

class ParticipantsBootServiceProvider extends ModuleServiceProvider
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

    public function registerSlots(): array
    {
        {$slots}
    }

    public function registerEventParticipantSources(): array
    {
        {$hook}
    }
}
PHP);

        File::put($source.'/TableSource.php', <<<PHP
<?php

namespace {$this->namespace};

use App\\Application\\EventParticipants\\DTOs\\EventParticipantsDTO;
use Tests\\Support\\EventParticipants\\FakeEventParticipantSource;

class TableSource extends FakeEventParticipantSource
{
    public function __construct()
    {
        parent::__construct(['{$event}' => new EventParticipantsDTO(unidentified: 2)]);
    }
}
PHP);

        ModuleModel::factory()->enabled()->create([
            'name' => self::MODULE,
            'path' => $this->modulesPath.'/'.self::MODULE,
            'namespace' => $this->namespace,
            'provider' => 'ParticipantsBootServiceProvider',
            'installed_at' => now(),
        ]);
    }
}
