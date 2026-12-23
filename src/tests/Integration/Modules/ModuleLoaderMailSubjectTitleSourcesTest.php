<?php

declare(strict_types=1);

namespace Tests\Integration\Modules;

use App\Application\Mail\DTOs\MailSubjectDTO;
use App\Application\Mail\Services\MailSubjectMuteServiceInterface;
use App\Application\Mail\Services\MailSubjectTitleSourceRegistryInterface;
use App\Domain\Modules\Entities\Module;
use App\Domain\Modules\Repositories\ModuleRepositoryInterface;
use App\Domain\Modules\ValueObjects\ModuleName;
use App\Infrastructure\Persistence\Eloquent\Models\ModuleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Modules\ModuleLoader;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\TestCase;

/** Booting a module registers its sources of titles under its name (core#1229), also when it breaks later on */
final class ModuleLoaderMailSubjectTitleSourcesTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string MODULE = 'titles-boot';

    private const string TYPE = self::MODULE.'.thing';

    private const string ID = '7';

    private string $modulesPath;

    private string $namespace;

    protected function setUp(): void
    {
        parent::setUp();

        // Unique namespace per test: provider classes cannot be unloaded between tests
        $this->namespace = 'Modules\\TitlesBoot'.str_replace('.', '', uniqid('S', true));
        $this->modulesPath = sys_get_temp_dir().'/gf-titles-boot-'.bin2hex(random_bytes(8));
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

        $this->assertSame('Los ecos', $this->title());
    }

    public function test_a_module_without_sources_keeps_the_stored_titles(): void
    {
        $this->writeModule('return parent::registerMailSubjectTitleSources();');

        $this->app->make(ModuleLoader::class)->bootModule($this->module());

        $this->assertSame([], $this->app->make(MailSubjectTitleSourceRegistryInterface::class)->ofOwner(self::MODULE));
        $this->assertSame('Stored', $this->title());
    }

    public function test_a_hook_that_throws_leaves_the_module_running_without_titles(): void
    {
        $this->writeModule('throw new \\RuntimeException("broken");');
        $loader = $this->app->make(ModuleLoader::class);

        $loader->bootModule($this->module());

        $this->assertTrue($loader->isLoaded(self::MODULE));
        $this->assertNull($this->title());
    }

    public function test_a_module_that_breaks_while_it_boots_never_passes_for_one_without_sources(): void
    {
        $this->writeModule('return [ThingSource::class];', register: 'throw new \\RuntimeException("broken");');

        try {
            $this->app->make(ModuleLoader::class)->bootModule($this->module());
        } catch (RuntimeException $exception) {
            $this->assertSame('broken', $exception->getMessage());
            $this->assertSame('Los ecos', $this->title());

            return;
        }

        $this->fail('The module breaks.');
    }

    private function title(): ?string
    {
        $user = UserModel::factory()->create();
        $mutes = $this->app->make(MailSubjectMuteServiceInterface::class);
        $mutes->mute($user, new MailSubjectDTO(self::TYPE, self::ID, 'Stored'));

        return $mutes->mutedFor($user)[0]->label;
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
        $id = self::ID;

        File::put($source.'/TitlesBootServiceProvider.php', <<<PHP
<?php

namespace {$this->namespace};

use App\\Modules\\ModuleServiceProvider;

class TitlesBootServiceProvider extends ModuleServiceProvider
{
    public function moduleName(): string
    {
        return '{$name}';
    }

    public function register(): void
    {
        {$register}
    }

    public function registerMailSubjectTitleSources(): array
    {
        {$hook}
    }
}
PHP);

        File::put($source.'/ThingSource.php', <<<PHP
<?php

namespace {$this->namespace};

use Tests\\Support\\Mail\\FakeMailSubjectTitleSource;

class ThingSource extends FakeMailSubjectTitleSource
{
    public function __construct()
    {
        parent::__construct('{$type}');
        \$this->set('{$id}', 'Los ecos');
    }
}
PHP);

        ModuleModel::factory()->enabled()->create([
            'name' => self::MODULE,
            'path' => $this->modulesPath.'/'.self::MODULE,
            'namespace' => $this->namespace,
            'provider' => 'TitlesBootServiceProvider',
            'installed_at' => now(),
        ]);
    }
}
