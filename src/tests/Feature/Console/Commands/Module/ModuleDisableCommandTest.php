<?php

declare(strict_types=1);

namespace Tests\Feature\Console\Commands\Module;

use App\Infrastructure\Persistence\Eloquent\Models\ModuleModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\Support\Modules\WritesModuleFiles;
use Tests\TestCase;

final class ModuleDisableCommandTest extends TestCase
{
    use LazilyRefreshDatabase;
    use WritesModuleFiles;

    protected function tearDown(): void
    {
        $this->deleteWrittenModules();

        parent::tearDown();
    }

    public function test_it_disables_an_enabled_module(): void
    {
        $module = ModuleModel::factory()->enabled()->create([
            'name' => 'test-module',
        ]);

        $this->artisanCommand('module:disable', ['module' => 'test-module'])
            ->expectsOutput('Module "test-module" has been disabled.')
            ->assertExitCode(0);

        $this->assertDatabaseHas('modules', [
            'id' => $module->id,
            'name' => 'test-module',
            'status' => 'disabled',
        ]);

        $module->refresh();
        $this->assertNull($module->enabled_at);
    }

    public function test_it_fails_when_module_not_found(): void
    {
        $this->artisanCommand('module:disable', ['module' => 'non-existent-module'])
            ->expectsOutput('Module "non-existent-module" not found.')
            ->assertExitCode(1);
    }

    public function test_it_fails_when_module_already_disabled(): void
    {
        ModuleModel::factory()->disabled()->create([
            'name' => 'test-module',
        ]);

        $this->artisanCommand('module:disable', ['module' => 'test-module'])
            ->expectsOutput('Module "test-module" is already disabled.')
            ->assertExitCode(1);
    }

    public function test_it_fails_when_dependents_exist(): void
    {
        // Create a module that is required by another
        ModuleModel::factory()->enabled()->create([
            'name' => 'required-module',
        ]);

        ModuleModel::factory()->enabled()->create([
            'name' => 'dependent-module',
            'dependencies' => ['required-module'],
        ]);

        $this->artisanCommand('module:disable', ['module' => 'required-module'])
            ->expectsOutput('Cannot disable module "required-module". It is required by: dependent-module')
            ->assertExitCode(1);

        $this->assertDatabaseHas('modules', [
            'name' => 'required-module',
            'status' => 'enabled',
        ]);
    }

    public function test_it_says_what_the_module_leaves_pending_and_disables_it(): void
    {
        $this->installModuleOnDisk('newsletter', <<<'PHP'
            public function warningsBeforeRemoval(\App\Domain\Modules\Enums\ModuleRemoval $removal): array
            {
                return ['Quedan <error>3</error> por borrar'];
            }
            PHP, enabled: true);

        $this->artisanCommand('module:disable', ['module' => 'newsletter'])
            ->expectsOutputToContain('Quedan <error>3</error> por borrar')
            ->expectsOutput('Module "newsletter" has been disabled.')
            ->assertExitCode(0);
    }

    public function test_it_says_when_the_module_could_not_be_asked_and_disables_it(): void
    {
        $this->installModuleOnDisk('newsletter', 'public function warningsBeforeRemoval(\App\Domain\Modules\Enums\ModuleRemoval $removal): array { throw new \RuntimeException(); }', enabled: true);

        $this->artisanCommand('module:disable', ['module' => 'newsletter'])
            ->expectsOutputToContain('Could not check whether the module leaves anything pending')
            ->expectsOutput('Module "newsletter" has been disabled.')
            ->assertExitCode(0);
    }

    /** For a module that dies when asked, which nothing else could turn off */
    public function test_it_can_be_told_not_to_ask(): void
    {
        $module = $this->installModuleOnDisk('newsletter', "public function warningsBeforeRemoval(\App\Domain\Modules\Enums\ModuleRemoval \$removal): array { return ['Quedan 3']; }", enabled: true);

        $this->artisanCommand('module:disable', ['module' => 'newsletter', '--without-asking' => true])
            ->doesntExpectOutputToContain('Quedan 3')
            ->doesntExpectOutputToContain('Could not check')
            ->expectsOutput('Module "newsletter" has been disabled.')
            ->assertExitCode(0);

        $this->assertSame('disabled', $module->refresh()->status);
    }

    public function test_a_module_others_need_says_only_that(): void
    {
        $this->installModuleOnDisk('newsletter', "public function warningsBeforeRemoval(\App\Domain\Modules\Enums\ModuleRemoval \$removal): array { return ['Quedan 3']; }", enabled: true);
        ModuleModel::factory()->enabled()->create(['name' => 'popups', 'dependencies' => ['newsletter']]);

        $this->artisanCommand('module:disable', ['module' => 'newsletter'])
            ->doesntExpectOutputToContain('Quedan 3')
            ->expectsOutput('Cannot disable module "newsletter". It is required by: popups')
            ->assertExitCode(1);
    }
}
