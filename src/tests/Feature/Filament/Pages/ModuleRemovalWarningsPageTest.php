<?php

declare(strict_types=1);

namespace Tests\Feature\Filament\Pages;

use App\Filament\Pages\ModulesPage;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\Support\Modules\WritesModuleFiles;
use Tests\TestCase;

/**
 * The panel says what a module leaves pending before turning it off or uninstalling it (core#1379). It
 * warns and never stops anybody, except for a box to tick before deleting data for good.
 */
final class ModuleRemovalWarningsPageTest extends TestCase
{
    use LazilyRefreshDatabase;
    use WritesModuleFiles;

    private const string WARNS = <<<'PHP'
        public function warningsBeforeRemoval(\App\Domain\Modules\Enums\ModuleRemoval $removal): array
        {
            return $removal === \App\Domain\Modules\Enums\ModuleRemoval::UninstallKeepingData ? [] : ['Quedan <b>3</b> por borrar: '.$removal->value];
        }
        PHP;

    private const string THROWS = 'public function warningsBeforeRemoval(\App\Domain\Modules\Enums\ModuleRemoval $removal): array { throw new \RuntimeException(); }';

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(UserModel::factory()->admin()->create());
    }

    protected function tearDown(): void
    {
        $this->deleteWrittenModules();

        parent::tearDown();
    }

    public function test_a_module_without_warnings_is_turned_off_at_once(): void
    {
        $module = $this->installModuleOnDisk('newsletter', '', enabled: true);

        Livewire::test(ModulesPage::class)
            ->call('confirmDisable', 'newsletter')
            ->assertSet('confirmingDisable', null)
            ->assertNotDispatched('open-modal')
            ->assertNotified(__('modules.filament.notifications.disabled', ['name' => 'Newsletter']));

        $this->assertSame('disabled', $module->refresh()->status);
    }

    public function test_one_with_warnings_is_turned_off_once_they_are_read(): void
    {
        $module = $this->installModuleOnDisk('newsletter', self::WARNS, enabled: true);

        $page = Livewire::test(ModulesPage::class)
            ->call('confirmDisable', 'newsletter')
            ->assertDispatched('open-modal', id: 'confirm-disable')
            ->assertSee('Quedan <b>3</b> por borrar: disable')
            ->assertDontSeeHtml('<b>3</b>')
            ->assertDontSee(__('modules.filament.confirm.unchecked_disable'));
        $this->assertSame('enabled', $module->refresh()->status);

        $page->call('disableModule', 'newsletter')
            ->assertSet('confirmingDisable', null)
            ->assertDispatched('close-modal', id: 'confirm-disable');
        $this->assertSame('disabled', $module->refresh()->status);
    }

    public function test_changing_ones_mind_leaves_it_on(): void
    {
        $module = $this->installModuleOnDisk('newsletter', self::WARNS, enabled: true);

        Livewire::test(ModulesPage::class)
            ->call('confirmDisable', 'newsletter')
            ->call('cancelDisable')
            ->assertSet('confirmingDisable', null)
            ->assertDispatched('close-modal', id: 'confirm-disable');

        $this->assertSame('enabled', $module->refresh()->status);
    }

    public function test_one_that_cannot_be_asked_can_be_turned_off_and_it_is_said(): void
    {
        $module = $this->installModuleOnDisk('newsletter', self::THROWS, enabled: true);

        Livewire::test(ModulesPage::class)
            ->call('confirmDisable', 'newsletter')
            ->assertSee(__('modules.filament.confirm.unchecked_disable'))
            ->call('disableModule', 'newsletter');

        $this->assertSame('disabled', $module->refresh()->status);
    }

    public function test_deleting_the_data_of_a_module_that_warns_takes_a_box(): void
    {
        $this->installModuleOnDisk('newsletter', self::WARNS);
        $box = __('modules.filament.confirm.accept_loss_label');

        $page = Livewire::test(ModulesPage::class)
            ->call('confirmUninstall', 'newsletter')
            ->assertDontSee('por borrar')
            ->assertDontSee($box)
            ->set('confirmDeleteData', true)
            ->assertSee('Quedan <b>3</b> por borrar: uninstall_deleting_data')
            ->assertSee($box)
            ->call('uninstallModule')
            ->assertHasErrors('acceptLoss');
        $this->assertDatabaseHas('modules', ['name' => 'newsletter']);

        $page->set('acceptLoss', true)->call('uninstallModule')->assertHasNoErrors();
        $this->assertDatabaseMissing('modules', ['name' => 'newsletter']);
    }

    public function test_keeping_the_data_takes_no_box(): void
    {
        $this->installModuleOnDisk('newsletter', self::WARNS);

        Livewire::test(ModulesPage::class)
            ->call('confirmUninstall', 'newsletter')
            ->call('uninstallModule')
            ->assertHasNoErrors();

        $this->assertDatabaseMissing('modules', ['name' => 'newsletter']);
    }

    /** The box is for what somebody has read: it never stays ticked for another module or another choice */
    public function test_the_box_starts_unticked_each_time(): void
    {
        $this->installModuleOnDisk('newsletter', self::WARNS);

        Livewire::test(ModulesPage::class)
            ->call('confirmUninstall', 'newsletter')
            ->set('confirmDeleteData', true)
            ->set('acceptLoss', true)
            ->set('confirmDeleteData', false)
            ->assertSet('acceptLoss', false)
            ->set('confirmDeleteData', true)
            ->set('acceptLoss', true)
            ->call('cancelUninstall')
            ->assertSet('acceptLoss', false);
    }

    public function test_one_that_cannot_be_asked_can_be_uninstalled_deleting_its_data_and_it_is_said(): void
    {
        $this->installModuleOnDisk('newsletter', self::THROWS);

        Livewire::test(ModulesPage::class)
            ->call('confirmUninstall', 'newsletter')
            ->set('confirmDeleteData', true)
            ->assertSee(__('modules.filament.confirm.unchecked_uninstall'))
            ->call('uninstallModule')
            ->assertHasNoErrors();

        $this->assertDatabaseMissing('modules', ['name' => 'newsletter']);
    }
}
