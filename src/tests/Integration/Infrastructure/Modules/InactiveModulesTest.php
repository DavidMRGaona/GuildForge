<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\Modules;

use App\Application\Modules\DTOs\RejectedModuleDTO;
use App\Application\Modules\Services\EnabledModulesResolverInterface;
use App\Application\Modules\Services\InactiveModulesInterface;
use App\Infrastructure\Persistence\Eloquent\Models\ModuleModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Mockery;
use Tests\TestCase;

/**
 * Installed modules that are not running now (core#1055): their tables are still there, but nothing
 * of theirs is loaded, so whoever reads every module must say they were left out.
 */
final class InactiveModulesTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_installed_disabled_and_incompatible_modules_are_listed_by_name(): void
    {
        ModuleModel::factory()->disabled()->create(['name' => 'surveys', 'installed_at' => now()]);
        ModuleModel::factory()->enabled()->create(['name' => 'forum', 'installed_at' => now()]);
        ModuleModel::factory()->enabled()->create(['name' => 'tournaments', 'installed_at' => now()]);
        // Discovered, never installed: it has no tables
        ModuleModel::factory()->disabled()->create(['name' => 'newsletter', 'installed_at' => null]);
        $resolver = Mockery::mock(EnabledModulesResolverInterface::class);
        $resolver->shouldReceive('rejected')->andReturn([new RejectedModuleDTO('tournaments', 'Torneos', [])]);
        $this->app->instance(EnabledModulesResolverInterface::class, $resolver);

        $this->assertSame(['surveys', 'tournaments'], $this->app->make(InactiveModulesInterface::class)->names());
    }

    public function test_an_enabled_module_that_is_not_loaded_is_broken_not_inactive(): void
    {
        ModuleModel::factory()->enabled()->create(['name' => 'forum', 'installed_at' => now()]);
        $resolver = Mockery::mock(EnabledModulesResolverInterface::class);
        $resolver->shouldReceive('rejected')->andReturn([]);
        $this->app->instance(EnabledModulesResolverInterface::class, $resolver);

        $modules = $this->app->make(InactiveModulesInterface::class)->read();
        $this->assertSame([], $modules->inactive);
        // Enabled and compatible, but nothing loaded it here: something to fix, not inactive
        $this->assertSame(['forum'], $modules->broken);
    }
}
