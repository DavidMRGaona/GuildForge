<?php

declare(strict_types=1);

namespace Tests\Integration\Modules;

use App\Application\Legal\DTOs\PolicyPiecesSetDTO;
use App\Application\Legal\Services\PrivacyPolicyPiecesReaderInterface;
use App\Application\Modules\Services\EnabledModulesResolverInterface;
use App\Domain\Modules\Repositories\ModuleRepositoryInterface;
use App\Domain\Modules\ValueObjects\ModuleName;
use App\Infrastructure\Persistence\Eloquent\Models\ModuleModel;
use App\Modules\ModuleLoader;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\File;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Booting a module registers its privacy policy pieces under its name (core#1278) */
final class ModuleLoaderPrivacyPolicyPiecesTest extends TestCase
{
    use LazilyRefreshDatabase;

    private string $modulesPath;

    private string $namespace;

    protected function setUp(): void
    {
        parent::setUp();

        // Unique namespace per test: provider classes cannot be unloaded between tests
        $this->namespace = 'Modules\\PolicyPiecesBoot'.str_replace('.', '', uniqid('S', true));
        $this->modulesPath = sys_get_temp_dir().'/gf-policy-pieces-boot-'.bin2hex(random_bytes(8));
        config(['modules.path' => $this->modulesPath]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->modulesPath);
        parent::tearDown();
    }

    #[Test]
    public function a_module_registers_its_pieces_and_they_are_read_under_its_name(): void
    {
        $set = $this->boot('pieces');

        $this->assertTrue($set->isComplete());
        $this->assertSame(['policy-pieces-boot.things'], array_map(static fn ($use): string => $use->key, $set->forModule('policy-pieces-boot')->uses ?? []));
        $this->assertSame([], $set->undeclared);
    }

    #[Test]
    public function a_running_module_that_offers_none_and_does_not_say_it_keeps_nothing_is_undeclared(): void
    {
        $set = $this->boot('none');

        $this->assertSame(['policy-pieces-boot'], $set->undeclared);
        $this->assertTrue($set->isComplete());
    }

    #[Test]
    public function a_module_that_says_it_keeps_nothing_needs_no_piece(): void
    {
        $set = $this->boot('nothing');

        $this->assertSame([], $set->undeclared);
        $this->assertSame([], $set->unreadable);
    }

    #[Test]
    public function pieces_together_with_keeps_nothing_leave_the_module_unreadable(): void
    {
        $set = $this->boot('contradiction');

        $this->assertSame(['policy-pieces-boot'], $set->unreadable);
        $this->assertNull($set->forModule('policy-pieces-boot'));
    }

    /**
     * Its sources say it does keep something: silent, it would be missing from a policy that looks complete.
     */
    #[Test]
    public function sources_of_personal_data_together_with_keeps_nothing_leave_the_module_unreadable(): void
    {
        $set = $this->boot('sources');

        $this->assertSame(['policy-pieces-boot'], $set->unreadable);
        $this->assertSame('sources_contradiction', $set->problems['policy-pieces-boot']['reason']);
        $this->assertFalse($set->isComplete());
        $this->assertSame([], $set->undeclared);
    }

    /**
     * What nearly every module does: only saying that nothing is kept makes its sources a contradiction.
     */
    #[Test]
    public function sources_of_personal_data_alone_are_no_contradiction(): void
    {
        $set = $this->boot('only_sources');

        $this->assertSame([], $set->unreadable);
        $this->assertSame(['policy-pieces-boot'], $set->undeclared);
    }

    #[Test]
    public function a_module_with_sources_and_pieces_says_its_own(): void
    {
        $set = $this->boot('sources_and_pieces');

        $this->assertSame([], $set->unreadable);
        $this->assertSame([], $set->undeclared);
        $this->assertNotNull($set->forModule('policy-pieces-boot'));
    }

    #[Test]
    public function sources_that_cannot_be_told_leave_a_module_that_keeps_nothing_unreadable_too(): void
    {
        $this->assertSame(['policy-pieces-boot'], $this->boot('sources_hook')->unreadable);
    }

    #[Test]
    public function a_hook_that_throws_leaves_the_module_unreadable(): void
    {
        $this->assertSame(['policy-pieces-boot'], $this->boot('hook')->unreadable);
    }

    #[Test]
    public function a_module_that_breaks_while_booting_keeps_its_pieces_and_is_not_said_to_be_running_without_them(): void
    {
        $set = $this->boot('register');

        // Registered before it booted, so a broken module never makes the policy look complete without it
        $this->assertSame(['policy-pieces-boot.things'], array_map(static fn ($use): string => $use->key, $set->forModule('policy-pieces-boot')->uses ?? []));
        $this->assertSame([], $set->undeclared);
    }

    private function boot(string $variant): PolicyPiecesSetDTO
    {
        $this->writeModule($variant);
        $module = $this->app->make(ModuleRepositoryInterface::class)->findByName(ModuleName::fromString('policy-pieces-boot'));
        $resolver = Mockery::mock(EnabledModulesResolverInterface::class);
        $resolver->shouldReceive('modules')->andReturn([$module]);
        $resolver->shouldReceive('rejected')->andReturn([]);
        $this->app->instance(EnabledModulesResolverInterface::class, $resolver);
        $this->app->forgetInstance(ModuleLoader::class);
        $this->app->forgetScopedInstances();

        $this->app->make(ModuleLoader::class)->boot();

        return $this->app->make(PrivacyPolicyPiecesReaderInterface::class)->read();
    }

    private function writeModule(string $variant): void
    {
        File::ensureDirectoryExists($this->modulesPath.'/policy-pieces-boot/src');

        $hook = match ($variant) {
            'pieces', 'register' => 'public function registerPrivacyPolicyPieces(): array { return [ThingsPieces::class]; }',
            'contradiction' => "public function registerPrivacyPolicyPieces(): array { return [ThingsPieces::class]; }\n    public function keepsNoPersonalData(): bool { return true; }",
            'sources' => 'public function keepsNoPersonalData(): bool { return true; } public function registerPersonalDataSources(): array { return [self::class]; }',
            'only_sources' => 'public function registerPersonalDataSources(): array { return [self::class]; }',
            'sources_and_pieces' => 'public function registerPersonalDataSources(): array { return [self::class]; } public function registerPrivacyPolicyPieces(): array { return [ThingsPieces::class]; }',
            'sources_hook' => "public function keepsNoPersonalData(): bool { return true; } public function registerPersonalDataSources(): array { throw new \\RuntimeException('secret detail'); }",
            'nothing' => 'public function keepsNoPersonalData(): bool { return true; }',
            'hook' => "public function registerPrivacyPolicyPieces(): array { throw new \\RuntimeException('secret detail'); }",
            default => '',
        };

        if ($variant === 'register') {
            $hook .= "\n    public function register(): void { throw new \\RuntimeException('The module could not boot.'); }";
        }

        File::put($this->modulesPath.'/policy-pieces-boot/src/PolicyPiecesBootServiceProvider.php', <<<PHP
<?php

namespace {$this->namespace};

use App\\Modules\\ModuleServiceProvider;

class PolicyPiecesBootServiceProvider extends ModuleServiceProvider
{
    public function moduleName(): string
    {
        return 'policy-pieces-boot';
    }

    {$hook}
}
PHP);

        File::put($this->modulesPath.'/policy-pieces-boot/src/ThingsPieces.php', <<<PHP
<?php

namespace {$this->namespace};

use App\\Application\\Legal\\Contracts\\AbstractPrivacyPolicyPieces;
use App\\Application\\Legal\\DTOs\\PolicyUseDTO;
use App\\Domain\\PersonalData\\PersonalDataLegalBasis;

class ThingsPieces extends AbstractPrivacyPolicyPieces
{
    public function uses(): array
    {
        return [new PolicyUseDTO('policy-pieces-boot.things', 'Cosas', 'Datos.', 'Base.', [PersonalDataLegalBasis::Contract], 'No.', 'Siempre.')];
    }
}
PHP);

        ModuleModel::factory()->enabled()->create([
            'name' => 'policy-pieces-boot',
            'path' => $this->modulesPath.'/policy-pieces-boot',
            'namespace' => $this->namespace,
            'provider' => 'PolicyPiecesBootServiceProvider',
            'installed_at' => now(),
        ]);
    }
}
