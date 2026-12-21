<?php

declare(strict_types=1);

namespace Tests\Integration\Modules;

use App\Application\Association\Fees\Services\FeeScheduleInterface;
use App\Application\Authorization\Contracts\AssociationMemberCountProviderInterface;
use App\Application\Authorization\Services\AssociationMemberCountInterface;
use App\Application\Modules\Services\SingleProviderRegistryInterface;
use App\Domain\Authorization\Enums\AssociationMemberCountSource;
use App\Domain\Authorization\Exceptions\AssociationMemberCountUnavailableException;
use App\Domain\Modules\Entities\Module;
use App\Domain\Modules\Repositories\ModuleRepositoryInterface;
use App\Domain\Modules\ValueObjects\ModuleName;
use App\Infrastructure\Modules\SingleProviders\UnreadableProviderHook;
use App\Infrastructure\Persistence\Eloquent\Models\ModuleModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Modules\ModuleLoader;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

/**
 * Booting a members module registers its association member count provider (core#1017), and a
 * members module whose boot fails still offers it: the count is then unavailable, never the
 * association role's holders instead.
 */
final class ModuleLoaderAssociationMemberCountBootTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string MODULE = 'members-boot';

    private string $modulesPath;

    private string $namespace;

    protected function setUp(): void
    {
        parent::setUp();

        // Unique namespace per test: provider classes cannot be unloaded between tests
        $this->namespace = 'Modules\\MembersBoot'.str_replace('.', '', uniqid('S', true));
        $this->modulesPath = sys_get_temp_dir().'/gf-members-boot-'.bin2hex(random_bytes(8));
        config(['modules.path' => $this->modulesPath]);
        $this->app->make(SingleProviderRegistryInterface::class)->clear();
        $this->roleHolders(2);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->modulesPath);
        parent::tearDown();
    }

    public function test_booting_a_members_module_registers_its_provider_and_the_core_reads_the_register(): void
    {
        $this->writeModule(offersCount: true);

        $this->app->make(ModuleLoader::class)->bootModule($this->module());

        $this->assertSame(
            [self::MODULE => $this->namespace.'\\MembersBootCountProvider'],
            $this->app->make(SingleProviderRegistryInterface::class)->registrationsOf(AssociationMemberCountProviderInterface::class),
        );

        $result = $this->app->make(AssociationMemberCountInterface::class)->current();
        $this->assertSame(5, $result->count);
        $this->assertSame(AssociationMemberCountSource::Register, $result->source);
    }

    public function test_a_module_without_the_hook_leaves_the_role_count(): void
    {
        $this->writeModule(offersCount: false);

        $this->app->make(ModuleLoader::class)->bootModule($this->module());

        $result = $this->app->make(AssociationMemberCountInterface::class)->current();
        $this->assertSame(2, $result->count);
        $this->assertSame(AssociationMemberCountSource::Role, $result->source);
    }

    public function test_a_fee_schedule_hook_that_throws_keeps_the_members_register_count(): void
    {
        $this->writeModule(offersCount: true, feeHookThrows: true);
        Log::spy();

        $this->app->make(ModuleLoader::class)->bootModule($this->module());

        $result = $this->app->make(AssociationMemberCountInterface::class)->current();
        $this->assertSame(5, $result->count);
        $this->assertSame(AssociationMemberCountSource::Register, $result->source);
        $this->assertFalse($this->app->make(FeeScheduleInterface::class)->currentFees()->isRead());
    }

    public function test_a_member_count_hook_that_throws_makes_the_count_unavailable_instead_of_the_role(): void
    {
        $this->writeModule(offersCount: true, countHookThrows: true);
        $log = Log::spy();

        $this->app->make(ModuleLoader::class)->bootModule($this->module());

        try {
            $this->app->make(AssociationMemberCountInterface::class)->current();
            $this->fail('The count should have been unavailable.');
        } catch (AssociationMemberCountUnavailableException) {
            // Offered but broken: never the role's holders instead
        }

        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['reason'] === 'unbuildable'
                && $context['provider'] === UnreadableProviderHook::class
                && $context['module'] === self::MODULE,
        );
    }

    public function test_a_members_module_whose_boot_fails_stays_asked_and_a_provider_that_then_throws_makes_the_count_unavailable(): void
    {
        // Its boot fails after its service provider was built: its provider stays registered and
        // is asked; here it cannot read the register either, so it throws
        $this->writeModule(offersCount: true, registerThrows: true);
        Log::spy();

        try {
            $this->app->make(ModuleLoader::class)->bootModule($this->module());
            $this->fail('The module was expected to fail while booting.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The module could not boot.', $exception->getMessage());
        }

        $this->expectException(AssociationMemberCountUnavailableException::class);

        $this->app->make(AssociationMemberCountInterface::class)->current();
    }

    private function module(): Module
    {
        $module = $this->app->make(ModuleRepositoryInterface::class)->findByName(ModuleName::fromString(self::MODULE));
        $this->assertNotNull($module);

        return $module;
    }

    private function roleHolders(int $count): void
    {
        $role = RoleModel::query()->firstOrCreate(['name' => 'socio'], ['display_name' => 'Socio']);

        for ($i = 0; $i < $count; $i++) {
            UserModel::factory()->create()->roles()->syncWithoutDetaching([$role->id]);
        }
    }

    private function writeModule(bool $offersCount, bool $registerThrows = false, bool $feeHookThrows = false, bool $countHookThrows = false): void
    {
        File::ensureDirectoryExists($this->modulesPath.'/'.self::MODULE.'/src');

        $hook = $offersCount ? <<<'PHP'

    public function registerAssociationMemberCountProvider(): ?string
    {
        return MembersBootCountProvider::class;
    }
PHP : '';

        if ($countHookThrows) {
            $hook = <<<'PHP'

    public function registerAssociationMemberCountProvider(): ?string
    {
        throw new \RuntimeException('Broken hook.');
    }
PHP;
        }

        $feeHook = $feeHookThrows ? <<<'PHP'

    public function registerFeeScheduleProvider(): ?string
    {
        throw new \RuntimeException('Broken hook.');
    }
PHP : '';

        $register = $registerThrows ? <<<'PHP'

    public function register(): void
    {
        throw new \RuntimeException('The module could not boot.');
    }
PHP : '';

        // A provider that can only read the register once the module booted
        $count = $registerThrows
            ? "throw new \\RuntimeException('The members register is not there.');"
            : 'return 5;';

        File::put($this->modulesPath.'/'.self::MODULE.'/src/MembersBootServiceProvider.php', <<<PHP
<?php

namespace {$this->namespace};

use App\\Modules\\ModuleServiceProvider;

class MembersBootServiceProvider extends ModuleServiceProvider
{
    public function moduleName(): string
    {
        return 'members-boot';
    }
{$hook}
{$feeHook}
{$register}
}
PHP);

        File::put($this->modulesPath.'/'.self::MODULE.'/src/MembersBootCountProvider.php', <<<PHP
<?php

namespace {$this->namespace};

use App\\Application\\Authorization\\Contracts\\AssociationMemberCountProviderInterface;

class MembersBootCountProvider implements AssociationMemberCountProviderInterface
{
    public function currentCount(): int
    {
        {$count}
    }
}
PHP);

        ModuleModel::factory()->enabled()->create([
            'name' => self::MODULE,
            'path' => $this->modulesPath.'/'.self::MODULE,
            'namespace' => $this->namespace,
            'provider' => 'MembersBootServiceProvider',
            'installed_at' => now(),
        ]);
    }
}
