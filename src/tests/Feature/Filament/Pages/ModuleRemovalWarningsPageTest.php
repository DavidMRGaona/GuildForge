<?php

declare(strict_types=1);

namespace Tests\Feature\Filament\Pages;

use App\Application\Modules\Services\ModuleManagerServiceInterface;
use App\Domain\Modules\ValueObjects\ModuleName;
use App\Filament\Pages\ModulesPage;
use App\Infrastructure\Persistence\Eloquent\Models\ModuleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Schema;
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

    /** As the help guide says to delete later what was kept (core#1379) */
    public function test_a_module_put_back_only_to_delete_its_data_takes_the_box_too(): void
    {
        $manager = $this->app->make(ModuleManagerServiceInterface::class);
        $this->installModuleOnDisk('newsletter', self::WARNS, table: 'newsletter_pending');
        $manager->migrate(new ModuleName('newsletter'));

        Livewire::test(ModulesPage::class)->call('confirmUninstall', 'newsletter')->call('uninstallModule')->assertHasNoErrors();
        $this->assertTrue(Schema::hasTable('newsletter_pending'));
        $this->installModuleOnDisk('newsletter', self::WARNS, installed: false, table: 'newsletter_pending');

        $page = Livewire::test(ModulesPage::class)
            ->call('confirmUninstall', 'newsletter')
            ->set('confirmDeleteData', true)
            ->call('uninstallModule')
            ->assertHasErrors('acceptLoss');
        $this->assertTrue(Schema::hasTable('newsletter_pending'));

        $page->set('acceptLoss', true)->call('uninstallModule')->assertHasNoErrors();
        $this->assertFalse(Schema::hasTable('newsletter_pending'));
    }

    public function test_a_module_others_need_says_so_instead_of_asking_to_confirm(): void
    {
        $module = $this->installModuleOnDisk('newsletter', self::WARNS, enabled: true);
        ModuleModel::factory()->enabled()->create(['name' => 'popups', 'dependencies' => ['newsletter']]);

        Livewire::test(ModulesPage::class)
            ->call('confirmDisable', 'newsletter')
            ->assertSet('confirmingDisable', null)
            ->assertNotDispatched('open-modal')
            ->assertNotified(__('modules.filament.notifications.cannot_disable', ['error' => 'Cannot disable module "newsletter". It is required by: popups']));

        $this->assertSame('enabled', $module->refresh()->status);
    }

    public function test_going_from_one_module_to_another_starts_again(): void
    {
        $says = fn (string $text): string => "public function warningsBeforeRemoval(\\App\\Domain\\Modules\\Enums\\ModuleRemoval \$removal): array { return ['{$text}']; }";
        $first = $this->installModuleOnDisk('newsletter', $says('Cosas del boletín'), enabled: true);
        $second = $this->installModuleOnDisk('popups', $says('Cosas de las ventanas'), enabled: true);

        Livewire::test(ModulesPage::class)
            ->call('confirmDisable', 'newsletter')
            ->assertSee('Cosas del boletín')
            ->call('confirmDisable', 'popups')
            ->assertSee('Cosas de las ventanas')
            ->assertDontSee('Cosas del boletín')
            ->call('disableModule', 'popups')
            ->assertSet('confirmingDisable', null)
            // And the same in the dialog to uninstall
            ->call('confirmUninstall', 'popups')
            ->set('confirmDeleteData', true)
            ->set('acceptLoss', true)
            ->call('confirmUninstall', 'newsletter')
            ->assertSet('confirmDeleteData', false)
            ->assertSet('acceptLoss', false)
            ->assertDontSee('Cosas de las ventanas');

        $this->assertSame(['enabled', 'disabled'], [$first->refresh()->status, $second->refresh()->status]);
    }

    /** Read with the title when it opens, and told when ticking a box changes it */
    public function test_the_dialogs_tell_a_screen_reader_what_they_warn_of(): void
    {
        $this->installModuleOnDisk('newsletter', self::WARNS, enabled: true);
        $this->installModuleOnDisk('popups', '');

        Livewire::test(ModulesPage::class)
            ->call('confirmDisable', 'newsletter')
            ->assertSeeHtml('aria-describedby="confirm-disable.warnings"')
            ->assertSeeHtml('id="confirm-disable.warnings"')
            ->call('cancelDisable')
            ->call('confirmUninstall', 'popups')
            ->assertSeeHtml('<div role="status">');
    }

    /** The cross, Escape and a click outside close it in the browser alone */
    public function test_closing_a_dialog_any_other_way_forgets_what_it_was_about(): void
    {
        $html = Livewire::test(ModulesPage::class)->html();

        $this->assertStringContainsString('x-on:modal-closed.window', $html);
        $this->assertStringContainsString('$wire.confirmingDisable) $wire.cancelDisable()', $html);
        $this->assertStringContainsString('$wire.confirmingUninstall) $wire.cancelUninstall()', $html);
    }

    /** The question may end the process, and then only the page still open can say what to do (core#1391) */
    public function test_the_page_explains_a_request_that_died(): void
    {
        $page = Livewire::test(ModulesPage::class)->instance();
        $this->assertInstanceOf(ModulesPage::class, $page);
        $notifications = $page->getErrorNotifications();

        foreach ([500, 504] as $status) {
            $this->assertSame(__('modules.filament.request_failed.title'), $notifications[$status]['title']);
            $this->assertSame(__('modules.filament.request_failed.body'), $notifications[$status]['body']);
        }

        $this->assertNotSame(__('modules.filament.request_failed.title'), $notifications['']['title']);
    }

    /** Its migrations are gone, so nothing could delete them (core#1412) */
    public function test_it_never_says_the_data_is_gone_when_its_tables_are_still_there(): void
    {
        $this->installModuleOnDisk('newsletter', '', table: 'newsletter_sends');
        $this->app->make(ModuleManagerServiceInterface::class)->migrate(new ModuleName('newsletter'));
        $this->deleteWrittenFolder('newsletter/database');

        Livewire::test(ModulesPage::class)
            ->call('confirmUninstall', 'newsletter')
            ->set('confirmDeleteData', true)
            ->call('uninstallModule')
            ->assertNotified(
                Notification::make()
                    ->title(__('modules.filament.notifications.uninstalled', ['name' => 'Newsletter']))
                    ->body(__('modules.filament.notifications.data_may_remain'))
                    ->warning()
                    ->persistent(),
            );

        $this->assertTrue(Schema::hasTable('newsletter_sends'));
        $this->assertDatabaseHas('uninstalled_modules', ['name' => 'newsletter']);
    }
}
