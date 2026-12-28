<?php

declare(strict_types=1);

namespace Tests\Feature\Console\Commands\Module;

use App\Application\Legal\Services\PolicyPiecesKeepRunnerInterface;
use App\Application\Modules\Services\ModuleManagerServiceInterface;
use App\Domain\Modules\Collections\ModuleCollection;
use App\Domain\Modules\Repositories\ModuleRepositoryInterface;
use App\Domain\Modules\ValueObjects\ModuleName;
use App\Infrastructure\Persistence\Eloquent\Models\ModuleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UninstalledModuleModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\Legal\FakePolicyPiecesKeepRunner;
use Tests\Support\Modules\WritesModuleFiles;
use Tests\TestCase;

/**
 * The way out for a module that breaks when asked what it leaves pending, which the panel cannot
 * uninstall (core#1391).
 */
final class ModuleUninstallCommandTest extends TestCase
{
    use LazilyRefreshDatabase;
    use WritesModuleFiles;

    private const string WARNS = 'public function warningsBeforeRemoval(\App\Domain\Modules\Enums\ModuleRemoval $removal): array { return ["Quedan <error>3</error>: ".$removal->value]; }';

    /** Whatever is asked of it is told, since nothing a test can catch looks like a fatal error */
    private const string TELLS_WHEN_ASKED = <<<'PHP'
        public static array $asked = [];
        public function warningsBeforeRemoval(\App\Domain\Modules\Enums\ModuleRemoval $removal): array { self::$asked[] = 'warnings'; return []; }
        public function registerPersonalDataSources(): array { self::$asked[] = 'sources'; return []; }
        public function registerPrivacyPolicyPieces(): array { self::$asked[] = 'pieces'; return []; }
        public function keepsNoPersonalData(): bool { self::$asked[] = 'keeps nothing'; return true; }
        PHP;

    protected function tearDown(): void
    {
        $this->deleteWrittenModules();

        parent::tearDown();
    }

    public function test_it_says_what_the_module_leaves_pending_and_keeps_its_data(): void
    {
        $this->newsletter(self::WARNS);

        $this->artisanCommand('module:uninstall', ['module' => 'newsletter'])
            ->expectsOutputToContain('Quedan <error>3</error>: uninstall_keeping_data')
            ->expectsOutputToContain($this->text('filament.confirm.personal_data_warning'))
            ->doesntExpectOutputToContain($this->text('commands.uninstall.not_asked'))
            ->expectsConfirmation($this->text('commands.uninstall.confirm_keep'), 'yes')
            ->expectsOutputToContain($this->text('filament.notifications.uninstalled'))
            ->expectsOutputToContain($this->text('commands.uninstall.noted'))
            ->assertExitCode(0);

        $this->assertUninstalled(dataDeleted: false, noted: true);
    }

    public function test_it_says_when_the_module_could_not_be_asked(): void
    {
        $this->newsletter('public function warningsBeforeRemoval(\App\Domain\Modules\Enums\ModuleRemoval $removal): array { throw new \RuntimeException(); }');

        $this->artisanCommand('module:uninstall', ['module' => 'newsletter', '--force' => true])
            ->expectsOutputToContain($this->text('filament.confirm.unchecked_uninstall'))
            ->assertExitCode(0);
    }

    public function test_a_module_that_keeps_nothing_about_people_leaves_no_note(): void
    {
        $this->newsletter('public function keepsNoPersonalData(): bool { return true; }');

        $this->artisanCommand('module:uninstall', ['module' => 'newsletter', '--force' => true])
            ->doesntExpectOutputToContain($this->text('filament.confirm.personal_data_warning'))
            ->doesntExpectOutputToContain($this->text('commands.uninstall.noted'))
            ->assertExitCode(0);

        $this->assertUninstalled(dataDeleted: false, noted: false);
    }

    /** Even though it would say it keeps nothing: nobody asked it */
    public function test_without_asking_none_of_its_code_runs_and_the_worst_is_noted(): void
    {
        // Before the module manager is built, which keeps the one it is given
        $keeper = new FakePolicyPiecesKeepRunner;
        $this->app->instance(PolicyPiecesKeepRunnerInterface::class, $keeper);
        $module = $this->newsletter(self::TELLS_WHEN_ASKED);

        $this->artisanCommand('module:uninstall', ['module' => 'newsletter', '--without-asking' => true])
            ->expectsOutputToContain($this->text('commands.uninstall.not_asked'))
            ->expectsOutputToContain($this->text('commands.uninstall.policy_copy'))
            ->expectsOutputToContain($this->text('filament.confirm.personal_data_warning'))
            ->expectsConfirmation($this->text('commands.uninstall.confirm_keep'), 'yes')
            ->expectsOutputToContain($this->text('commands.uninstall.noted'))
            ->assertExitCode(0);

        $this->assertFalse(class_exists($module->namespace.'\\WrittenServiceProvider', false), 'Its provider was loaded');
        $this->assertSame([], $keeper->modules);
        $this->assertUninstalled(dataDeleted: false, noted: true);
    }

    public function test_deleting_the_data_asks_twice(): void
    {
        $module = $this->newsletter(self::TELLS_WHEN_ASKED);

        $this->artisanCommand('module:uninstall', ['module' => 'newsletter', '--without-asking' => true, '--delete-data' => true])
            ->expectsOutputToContain($this->text('commands.uninstall.delete_warning'))
            ->expectsOutputToContain($this->text('commands.uninstall.delete_may_stop'))
            ->doesntExpectOutputToContain($this->text('commands.uninstall.policy_copy'))
            ->expectsConfirmation($this->text('commands.uninstall.confirm_delete'), 'yes')
            ->expectsQuestion($this->text('commands.uninstall.type_name'), 'newsletter')
            ->expectsOutputToContain($this->text('filament.notifications.data_deleted'))
            ->assertExitCode(0);

        $this->assertFalse(class_exists($module->namespace.'\\WrittenServiceProvider', false), 'Its provider was loaded');
        $this->assertUninstalled(dataDeleted: true, noted: false);
    }

    public function test_the_wrong_name_deletes_nothing(): void
    {
        $this->newsletter();

        $this->artisanCommand('module:uninstall', ['module' => 'newsletter', '--delete-data' => true])
            ->expectsConfirmation($this->text('commands.uninstall.confirm_delete'), 'yes')
            ->expectsQuestion($this->text('commands.uninstall.type_name'), 'news')
            ->expectsOutputToContain($this->text('commands.uninstall.name_mismatch'))
            ->assertExitCode(1);

        $this->assertUntouched();
    }

    #[DataProvider('bothWays')]
    public function test_changing_ones_mind_leaves_it_there(bool $deleteData, string $question): void
    {
        $this->newsletter();

        $this->artisanCommand('module:uninstall', ['module' => 'newsletter', '--delete-data' => $deleteData])
            ->expectsConfirmation($this->text($question), 'no')
            ->expectsOutputToContain($this->text('commands.uninstall.cancelled'))
            ->assertExitCode(1);

        $this->assertUntouched();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_with_nobody_to_answer_it_does_nothing_unless_forced(bool $deleteData): void
    {
        $this->newsletter();
        $options = ['module' => 'newsletter', '--delete-data' => $deleteData, '--no-interaction' => true];

        $this->artisanCommand('module:uninstall', $options)
            ->expectsOutputToContain($this->text('commands.uninstall.needs_force'))
            ->assertExitCode(1);
        $this->assertUntouched();

        $this->artisanCommand('module:uninstall', [...$options, '--force' => true])->assertExitCode(0);
        $this->assertUninstalled(dataDeleted: $deleteData, noted: ! $deleteData);
    }

    /**
     * @return iterable<string, array{bool, string}>
     */
    public static function bothWays(): iterable
    {
        yield 'keeping its data' => [false, 'commands.uninstall.confirm_keep'];
        yield 'deleting its data' => [true, 'commands.uninstall.confirm_delete'];
    }

    /** What an attempt cut short while deleting its files leaves: its tables, and nothing to undo them with */
    #[TestWith([false])]
    #[TestWith([true])]
    public function test_it_never_says_the_data_is_gone_while_its_tables_are_there(bool $withoutAsking): void
    {
        $this->newsletter();
        $this->deleteWrittenFolder('newsletter/database');

        $this->artisanCommand('module:uninstall', ['module' => 'newsletter', '--without-asking' => $withoutAsking, '--delete-data' => true, '--force' => true])
            ->expectsOutputToContain($this->text('commands.uninstall.tables_left'))
            ->doesntExpectOutputToContain($this->text('filament.notifications.data_deleted'))
            ->assertExitCode(0);

        $this->assertUninstalled(dataDeleted: false, noted: true);
    }

    public function test_without_its_files_its_data_cannot_be_deleted_and_it_says_how_to_go_on(): void
    {
        $this->newsletter();
        $this->deleteWrittenFolder('newsletter');

        $this->artisanCommand('module:uninstall', ['module' => 'newsletter', '--delete-data' => true])
            ->expectsOutput($this->text('commands.uninstall.files_gone'))
            ->doesntExpectOutputToContain($this->text('commands.uninstall.delete_warning'))
            ->assertExitCode(1);
        $this->assertDatabaseHas('modules', ['name' => 'newsletter']);

        $this->artisanCommand('module:uninstall', ['module' => 'newsletter', '--force' => true])->assertExitCode(0);
        $this->assertUninstalled(dataDeleted: false, noted: true);
    }

    /** One that dies when asked dies when it is disabled too, unless it is not asked then either */
    #[TestWith([false, 'El módulo newsletter está habilitado. Deshabilítalo antes con: php artisan module:disable newsletter'])]
    #[TestWith([true, 'El módulo newsletter está habilitado. Deshabilítalo antes con: php artisan module:disable newsletter --without-asking'])]
    public function test_an_enabled_module_has_to_be_disabled_first(bool $withoutAsking, string $told): void
    {
        $module = $this->installModuleOnDisk('newsletter', '', enabled: true);

        $this->artisanCommand('module:uninstall', ['module' => 'newsletter', '--without-asking' => $withoutAsking, '--force' => true])
            ->expectsOutput($told)
            ->assertExitCode(1);

        $this->assertSame('enabled', $module->refresh()->status);
    }

    public function test_one_enabled_while_the_question_waits_is_not_uninstalled(): void
    {
        $model = $this->installModuleOnDisk('newsletter', '');
        $modules = $this->app->make(ModuleRepositoryInterface::class);
        $disabled = $modules->findByName(new ModuleName('newsletter'));
        $model->update(['status' => 'enabled']);
        $manager = Mockery::mock(ModuleManagerServiceInterface::class);
        $manager->shouldReceive('find')->twice()->andReturn($disabled, $modules->findByName(new ModuleName('newsletter')));
        $manager->shouldReceive('getDependents')->andReturn(new ModuleCollection);
        $manager->shouldNotReceive('uninstall');
        $this->app->instance(ModuleManagerServiceInterface::class, $manager);

        $this->artisanCommand('module:uninstall', ['module' => 'newsletter', '--delete-data' => true, '--force' => true])
            ->expectsOutputToContain('php artisan module:disable newsletter')
            ->assertExitCode(1);
    }

    #[DataProvider('namesOfNoModule')]
    public function test_it_fails_when_there_is_no_such_module(string $name): void
    {
        $this->artisanCommand('module:uninstall', ['module' => $name, '--force' => true])
            ->expectsOutputToContain((string) __('modules.errors.not_found', ['name' => $name]))
            ->assertExitCode(1);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function namesOfNoModule(): iterable
    {
        yield 'nobody has it' => ['newsletter'];
        yield 'it cannot be a name' => ['News Letter'];
    }

    public function test_a_module_others_need_says_only_that(): void
    {
        $this->newsletter(self::WARNS);
        ModuleModel::factory()->enabled()->create(['name' => 'popups', 'dependencies' => ['newsletter']]);

        $this->artisanCommand('module:uninstall', ['module' => 'newsletter', '--force' => true])
            ->doesntExpectOutputToContain('Quedan')
            ->expectsOutputToContain((string) __('modules.errors.cannot_uninstall_with_dependents', ['name' => 'newsletter', 'dependents' => 'popups']))
            ->assertExitCode(1);

        $this->assertUntouched();
    }

    public function test_a_migration_that_cannot_be_undone_leaves_it_there_to_be_uninstalled_keeping_its_data(): void
    {
        $this->newsletter(brokenMigration: true);
        $log = Log::spy();
        $options = ['module' => 'newsletter', '--without-asking' => true, '--force' => true];

        $this->artisanCommand('module:uninstall', [...$options, '--delete-data' => true])
            ->expectsOutputToContain('its migrations could not be undone')
            ->assertExitCode(1);
        $this->assertUntouched();
        $log->shouldHaveReceived('info')->withArgs(static fn (string $message): bool => $message === 'Uninstalling a module')->once();
        $log->shouldNotHaveReceived('info', static fn (string $message): bool => $message === 'Module uninstalled');

        $this->artisanCommand('module:uninstall', $options)->assertExitCode(0);
        $this->assertUninstalled(dataDeleted: false, noted: true);
    }

    private function newsletter(string $declares = '', bool $brokenMigration = false): ModuleModel
    {
        $module = $this->installModuleOnDisk('newsletter', $declares, table: 'newsletter_sends');

        // Before it runs: Laravel reads each file once
        if ($brokenMigration) {
            $this->breakWrittenMigration('newsletter');
        }

        $this->app->make(ModuleManagerServiceInterface::class)->migrate(new ModuleName('newsletter'));

        return $module;
    }

    private function text(string $key): string
    {
        return (string) __('modules.'.$key, ['name' => 'newsletter']);
    }

    private function assertUninstalled(bool $dataDeleted, bool $noted): void
    {
        $this->assertDatabaseMissing('modules', ['name' => 'newsletter']);
        $this->assertDirectoryDoesNotExist($this->writtenModulesPath.'/newsletter');
        $this->assertSame(! $dataDeleted, Schema::hasTable('newsletter_sends'));
        $this->assertSame($noted, UninstalledModuleModel::query()->whereKey('newsletter')->exists());
    }

    private function assertUntouched(): void
    {
        $this->assertDatabaseHas('modules', ['name' => 'newsletter', 'status' => 'disabled']);
        $this->assertFileExists($this->writtenModulesPath.'/newsletter/module.json');
        $this->assertTrue(Schema::hasTable('newsletter_sends'));
        $this->assertDatabaseEmpty('uninstalled_modules');
    }
}
