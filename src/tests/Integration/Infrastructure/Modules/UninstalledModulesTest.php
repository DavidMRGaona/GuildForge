<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\Modules;

use App\Application\Modules\Services\InactiveModulesInterface;
use App\Application\Modules\Services\ModuleManagerServiceInterface;
use App\Application\Modules\Services\UninstalledModulesInterface;
use App\Application\PeriodActivities\Services\PeriodActivitiesInterface;
use App\Application\PersonalData\Services\PersonalDataReaderInterface;
use App\Domain\Modules\Exceptions\ModuleCannotUninstallException;
use App\Domain\Modules\ValueObjects\ModuleName;
use App\Domain\PeriodActivities\ValueObjects\ActivityPeriod;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\ModuleModel;
use App\Infrastructure\Persistence\Eloquent\Models\SettingModel;
use App\Infrastructure\Persistence\Eloquent\Models\UninstalledModuleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Modules\ModuleLoader;
use DateTimeImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

/**
 * A module uninstalled without deleting its data goes on being named to whoever exports or erases
 * somebody's data (core#1070), until it is turned on again or its data is deleted.
 */
final class UninstalledModulesTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string MIGRATION = <<<'PHP'
        <?php

        use Illuminate\Database\Migrations\Migration;
        use Illuminate\Database\Schema\Blueprint;
        use Illuminate\Support\Facades\Schema;

        return new class extends Migration
        {
            public function up(): void
            {
                Schema::create('gametables_guests', function (Blueprint $table): void {
                    $table->id();
                    $table->string('email');
                });
            }

            public function down(): void
            {
                Schema::dropIfExists('gametables_guests');
            }
        };
        PHP;

    private string $modulesPath;

    private string $namespace;

    protected function setUp(): void
    {
        parent::setUp();

        // Unique namespace per test: provider classes cannot be unloaded between tests
        $this->namespace = 'Modules\\Uninstalled'.str_replace('.', '', uniqid('S', true));
        $this->modulesPath = sys_get_temp_dir().'/gf-uninstalled-'.bin2hex(random_bytes(8));
        config(['modules.path' => $this->modulesPath]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->modulesPath);
        parent::tearDown();
    }

    public function test_a_module_uninstalled_keeping_its_data_is_named_by_the_name_people_read(): void
    {
        $this->installModule();

        $this->uninstall();

        $this->assertDatabaseMissing('modules', ['name' => 'game-tables']);
        $this->assertTrue(Schema::hasTable('gametables_guests'));
        $this->assertSame(['game-tables' => 'Mesas de juego'], UninstalledModuleModel::query()->pluck('display_name', 'name')->all());

        $modules = $this->app->make(InactiveModulesInterface::class)->read();
        $this->assertSame(['Mesas de juego'], $modules->inactive);
        $this->assertSame(['Mesas de juego'], $modules->uninstalled);
        $this->assertSame([], $modules->broken);
    }

    public function test_every_answer_over_all_sources_names_it_and_none_is_blocked(): void
    {
        $this->installModule();
        $this->uninstall();

        $reader = $this->app->make(PersonalDataReaderInterface::class);
        $subject = PersonalDataSubject::forEmail('guest@example.org');

        foreach ([$reader->describe(), $reader->exportFor($subject), $reader->previewErasure($subject), $reader->eraseFor($subject)] as $result) {
            $this->assertTrue($result->isRead());
            $this->assertSame(['Mesas de juego'], $result->inactiveModules);
        }
    }

    public function test_a_module_uninstalled_deleting_its_data_leaves_no_note(): void
    {
        $this->installModule();

        $this->uninstall(deleteData: true);

        $this->assertFalse(Schema::hasTable('gametables_guests'));
        $this->assertNothingLeft();
        $this->assertFalse(class_exists($this->namespace.'\\GameTablesServiceProvider', false), 'Asked for nothing: its data is gone');
    }

    /** An uninstall cut short while deleting its files, and run again deleting its data (core#1412) */
    public function test_deleting_the_data_without_its_migrations_is_noted_since_its_tables_are_still_there(): void
    {
        $this->installModule();
        File::deleteDirectory($this->modulesPath.'/game-tables/database');

        $this->uninstall(deleteData: true);

        $this->assertDatabaseMissing('modules', ['name' => 'game-tables']);
        $this->assertTrue(Schema::hasTable('gametables_guests'));
        $this->assertSame(['Mesas de juego'], $this->app->make(InactiveModulesInterface::class)->names());
    }

    /** The files of some of its migrations are gone: the others are undone, and tables are left all the same */
    public function test_deleting_only_a_part_of_its_tables_is_noted(): void
    {
        $this->installModule();
        $this->createTable('gametables_players');

        $this->uninstall(deleteData: true);

        $this->assertFalse(Schema::hasTable('gametables_guests'));
        $this->assertTrue(Schema::hasTable('gametables_players'));
        $this->assertSame(['Mesas de juego'], $this->app->make(InactiveModulesInterface::class)->names());
    }

    /** Its tables were to be deleted and are there: nobody is told that they are gone */
    public function test_tables_left_are_noted_whatever_the_module_says_it_keeps(): void
    {
        $this->installModule(declares: 'public function keepsNoPersonalData(): bool { return true; }');
        File::deleteDirectory($this->modulesPath.'/game-tables/database');

        $this->uninstall(deleteData: true);

        $this->assertSame(['Mesas de juego'], $this->app->make(InactiveModulesInterface::class)->names());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_deleting_the_data_of_a_module_without_tables_raises_no_alarm(bool $withoutAsking): void
    {
        $this->installModule(migration: false);
        UninstalledModuleModel::query()->create(['name' => 'game-tables', 'display_name' => 'Mesas de juego', 'uninstalled_at' => now()]); // of an earlier time

        $this->uninstall(deleteData: true, withoutAsking: $withoutAsking);

        $this->assertNothingLeft();
    }

    public function test_when_its_tables_cannot_be_listed_it_is_noted(): void
    {
        $this->installModule();
        $schema = $this->app->make('db')->connection()->getSchemaBuilder();
        Schema::swap(new readonly class($schema)
        {
            public function __construct(private Builder $schema) {}

            /**
             * @param  array<mixed>  $arguments
             */
            public function __call(string $method, array $arguments): mixed
            {
                return $method === 'getTableListing' ? throw new RuntimeException('Not now') : $this->schema->{$method}(...$arguments);
            }
        });

        $this->uninstall(deleteData: true);

        $this->assertFalse($schema->hasTable('gametables_guests'));
        $this->assertSame(['Mesas de juego'], $this->app->make(InactiveModulesInterface::class)->names());
    }

    /** `game-tables` and `game-tables-extra`: the second one's tables start with the prefix of the first */
    #[TestWith(['installed'])]
    #[TestWith(['uninstalled'])]
    public function test_the_tables_of_a_module_with_a_longer_name_are_not_its_own(string $other): void
    {
        $this->installModule();
        $this->createTable('game_tables_extra_maps');
        $other === 'installed'
            ? ModuleModel::factory()->enabled()->create(['name' => 'game-tables-extra'])
            : UninstalledModuleModel::query()->create(['name' => 'game-tables-extra', 'display_name' => 'Extra', 'uninstalled_at' => now()]);

        $this->uninstall(deleteData: true);

        $this->assertDatabaseMissing('uninstalled_modules', ['name' => 'game-tables']);
    }

    /** A folder linked from elsewhere, such as a copy somebody works on: only the link is the site's */
    #[TestWith([false])]
    #[TestWith([true])]
    public function test_a_linked_folder_is_unlinked_and_what_it_leads_to_stays(bool $deleteData): void
    {
        $this->installModule();
        $elsewhere = $this->modulesPath.'/.elsewhere';
        File::moveDirectory($this->modulesPath.'/game-tables', $elsewhere);
        symlink($elsewhere, $this->modulesPath.'/game-tables');

        $this->uninstall($deleteData);

        $this->assertDatabaseMissing('modules', ['name' => 'game-tables']);
        $this->assertFalse(is_link($this->modulesPath.'/game-tables'));
        $this->assertFileExists($elsewhere.'/module.json');
    }

    /** Laravel says it deleted the folder also when something in it could not be */
    public function test_a_module_whose_files_could_not_be_deleted_is_not_uninstalled(): void
    {
        $this->installModule();
        File::partialMock()->shouldReceive('deleteDirectory')->once()->andReturn(true);

        try {
            $this->uninstall();
            $this->fail('The uninstall should have failed.');
        } catch (ModuleCannotUninstallException $exception) {
            $this->assertStringContainsString('Failed to delete module directory', $exception->getMessage());
        } finally {
            File::swap(new Filesystem);
        }

        $this->assertDatabaseHas('modules', ['name' => 'game-tables']);
        $this->uninstall();
        $this->assertDatabaseMissing('modules', ['name' => 'game-tables']);
    }

    public function test_installing_it_again_names_it_until_it_is_turned_on_and_never_twice(): void
    {
        $this->installModule();
        $this->uninstall();

        // Back on the site, not turned on yet: its tables are still nobody's
        $this->writeModule();
        $this->manager()->discover();
        $this->assertSame(['Mesas de juego'], $this->app->make(InactiveModulesInterface::class)->names());

        $this->manager()->enable(ModuleName::fromString('game-tables'));
        $this->assertDatabaseEmpty('uninstalled_modules');
        $this->assertSame([], $this->app->make(InactiveModulesInterface::class)->names());

        $this->manager()->disable(ModuleName::fromString('game-tables'));
        $modules = $this->app->make(InactiveModulesInterface::class)->read();
        $this->assertSame(['game-tables'], $modules->inactive);
        $this->assertSame([], $modules->uninstalled);
    }

    public function test_a_note_left_behind_never_names_an_installed_module_twice(): void
    {
        ModuleModel::factory()->disabled()->create(['name' => 'game-tables', 'installed_at' => now()]);
        UninstalledModuleModel::query()->create(['name' => 'game-tables', 'display_name' => 'Mesas de juego', 'uninstalled_at' => now()]);

        $this->assertSame(['game-tables'], $this->app->make(InactiveModulesInterface::class)->names());
    }

    public function test_putting_it_back_only_to_delete_its_data_takes_the_note_away(): void
    {
        $this->installModule();
        $this->uninstall();
        $this->writeModule();
        $this->manager()->discover();

        $this->uninstall(deleteData: true);

        $this->assertFalse(Schema::hasTable('gametables_guests'));
        $this->assertNothingLeft();
    }

    public function test_putting_it_back_and_taking_it_away_again_keeps_the_note(): void
    {
        $this->installModule();
        $this->uninstall();
        $this->writeModule();
        $this->manager()->discover();

        $this->uninstall();

        $this->assertSame(['Mesas de juego'], $this->app->make(InactiveModulesInterface::class)->names());
    }

    /**
     * @return iterable<string, array{array{declares?: string, migration?: bool, installed?: bool, settings?: bool}}>
     */
    public static function nothingAboutPeople(): iterable
    {
        yield 'it says it keeps nothing about people' => [['declares' => 'public function keepsNoPersonalData(): bool { return true; }']];
        yield 'it says so and has saved settings' => [['declares' => 'public function keepsNoPersonalData(): bool { return true; }', 'settings' => true]];
        yield 'it was never turned on' => [['installed' => false]];
    }

    /**
     * @param  array{declares?: string, migration?: bool, installed?: bool, settings?: bool}  $module
     */
    #[DataProvider('nothingAboutPeople')]
    public function test_a_module_that_certainly_leaves_nothing_about_people_is_not_named(array $module): void
    {
        $this->installModule(...$module);

        $this->uninstall();

        $this->assertNothingLeft();
    }

    /**
     * @return iterable<string, array{array{declares?: string, migration?: bool, settings?: bool, provider?: bool, core?: string}}>
     */
    public static function whatCannotBeTold(): iterable
    {
        yield 'it has tables and says nothing' => [[]];
        yield 'it has no tables nor settings, but may send data elsewhere' => [['migration' => false]];
        yield 'it has a source' => [['migration' => false, 'declares' => 'public function registerPersonalDataSources(): array { return [self::class]; }']];
        yield 'it contradicts itself' => [['declares' => 'public function keepsNoPersonalData(): bool { return true; } public function registerPersonalDataSources(): array { return [self::class]; }']];
        yield 'it cannot say' => [['migration' => false, 'declares' => 'public function keepsNoPersonalData(): bool { throw new \RuntimeException; }']];
        yield 'its provider is missing' => [['migration' => false, 'provider' => false]];
        yield 'it is not compatible, so none of its code runs' => [['declares' => 'public function keepsNoPersonalData(): bool { return true; }', 'core' => '^99.0']];
    }

    /**
     * @param  array{declares?: string, migration?: bool, settings?: bool, provider?: bool, core?: string}  $module
     */
    #[DataProvider('whatCannotBeTold')]
    public function test_whatever_cannot_be_told_is_named(array $module): void
    {
        $this->installModule(...$module);

        $this->uninstall();

        $this->assertSame(['Mesas de juego'], $this->app->make(InactiveModulesInterface::class)->names());
    }

    public function test_a_module_whose_files_are_gone_is_named(): void
    {
        $this->installModule();
        File::deleteDirectory($this->modulesPath.'/game-tables');

        $this->uninstall();

        $this->assertSame(['Mesas de juego'], $this->app->make(InactiveModulesInterface::class)->names());
    }

    public function test_asking_a_disabled_module_what_it_keeps_does_not_turn_it_on(): void
    {
        $this->installModule(declares: 'public function register(): void { throw new \RuntimeException("Registered"); } public function keepsNoPersonalData(): bool { return true; }');

        $this->uninstall();

        $this->assertNothingLeft();
        $this->assertFalse($this->app->make(ModuleLoader::class)->isLoaded('game-tables'));
    }

    public function test_the_note_and_the_uninstall_go_together(): void
    {
        $this->installModule();
        // Fails once the note is written: it must not stay on its own
        $this->app->make('events')->listen('eloquent.saved: '.UninstalledModuleModel::class, static fn () => throw new RuntimeException('Lost in the middle'));

        try {
            $this->uninstall();
            $this->fail('The uninstall should have failed.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Lost in the middle', $exception->getMessage());
        }

        $this->assertDatabaseEmpty('uninstalled_modules');
        // Still listed as installed, so its data still has a name, and it can be tried again
        $this->assertSame(['game-tables'], $this->app->make(InactiveModulesInterface::class)->names());
    }

    /**
     * Between a deployment and its migration, for example.
     */
    public function test_nothing_is_touched_when_what_it_leaves_could_not_be_noted_down(): void
    {
        $this->installModule();
        $this->manager()->enable(ModuleName::fromString('game-tables'));
        $unreadable = Mockery::mock(UninstalledModulesInterface::class);
        $unreadable->shouldReceive('labels')->andThrow(new RuntimeException('no such table'));
        $this->useNotes($unreadable);

        foreach ([false, true] as $deleteData) {
            try {
                $this->uninstall($deleteData);
                $this->fail('The uninstall should have been refused.');
            } catch (ModuleCannotUninstallException $exception) {
                $this->assertSame(__('modules.errors.uninstalled_notes_unreadable'), $exception->getMessage());
            }
        }

        $this->assertDatabaseHas('modules', ['name' => 'game-tables', 'status' => 'enabled']);
        $this->assertFileExists($this->modulesPath.'/game-tables/module.json');
        $this->assertTrue(Schema::hasTable('gametables_guests'));
    }

    public function test_a_note_that_cannot_be_taken_away_never_stops_a_module_from_being_turned_on(): void
    {
        $this->installModule();
        $unwritable = Mockery::mock(UninstalledModulesInterface::class);
        $unwritable->shouldReceive('forget')->once()->andThrow(new RuntimeException('no such table'));
        $this->useNotes($unwritable);

        $this->manager()->enable(ModuleName::fromString('game-tables'));

        $this->assertDatabaseHas('modules', ['name' => 'game-tables', 'status' => 'enabled']);
    }

    /**
     * Nothing undone proves nothing: the tables of the version uninstalled before are still there.
     */
    public function test_deleting_the_data_with_a_version_without_the_old_migrations_keeps_the_note(): void
    {
        $this->installModule();
        $this->uninstall();
        $this->writeModule(migration: false);
        $this->manager()->discover();

        $this->uninstall(deleteData: true);

        $this->assertTrue(Schema::hasTable('gametables_guests'));
        $this->assertSame(['Mesas de juego'], $this->app->make(InactiveModulesInterface::class)->names());
    }

    /**
     * @return iterable<string, array{array<string, string>, array<string, string>}>
     */
    public static function changesWhileReading(): iterable
    {
        yield 'turned on in between: only the first reading has the note' => [['game-tables' => 'Mesas de juego'], []];
        yield 'uninstalled in between: only the second one has it' => [[], ['game-tables' => 'Mesas de juego']];
    }

    /**
     * @param  array<string, string>  $before
     * @param  array<string, string>  $after
     */
    #[DataProvider('changesWhileReading')]
    public function test_a_module_changed_by_another_process_while_reading_is_never_missing(array $before, array $after): void
    {
        $notes = Mockery::mock(UninstalledModulesInterface::class);
        $notes->shouldReceive('labels')->twice()->andReturn($before, $after);
        $this->app->instance(UninstalledModulesInterface::class, $notes);

        $this->assertSame(['Mesas de juego'], $this->app->make(InactiveModulesInterface::class)->names());
    }

    public function test_period_activities_tell_it_apart_from_the_modules_that_are_not_running(): void
    {
        ModuleModel::factory()->disabled()->create(['name' => 'surveys', 'installed_at' => now()]);
        $this->installModule();
        $this->uninstall();

        $result = $this->app->make(PeriodActivitiesInterface::class)->activities(new ActivityPeriod(new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2027-01-01')));

        $this->assertSame(['surveys'], $result->inactiveModules);
        $this->assertSame(['Mesas de juego'], $result->uninstalledModules);
        $this->assertTrue($result->isComplete());
    }

    public function test_a_refused_uninstall_leaves_no_note(): void
    {
        $this->installModule();
        ModuleModel::factory()->enabled()->create(['name' => 'tournaments', 'dependencies' => ['game-tables']]);

        try {
            $this->uninstall();
            $this->fail('The uninstall should have been refused.');
        } catch (ModuleCannotUninstallException) {
            $this->assertDatabaseEmpty('uninstalled_modules');
        }
    }

    public function test_notes_that_cannot_be_read_are_never_an_empty_list(): void
    {
        Schema::drop('uninstalled_modules');

        $this->expectException(QueryException::class);

        $this->app->make(InactiveModulesInterface::class)->names();
    }

    /** Two lines, so one cut short in the middle is known by the second one missing (core#1391) */
    public function test_it_is_logged_when_it_starts_and_when_it_ends(): void
    {
        $this->installModule();
        $this->actingAs($admin = UserModel::factory()->admin()->create());
        $version = ModuleModel::query()->where('name', 'game-tables')->value('version');
        $log = Log::spy();

        $this->uninstall();

        $context = ['module' => 'game-tables', 'version' => $version, 'delete_data' => false, 'asked' => true, 'actor_id' => $admin->id];
        $log->shouldHaveReceived('info')->with('Uninstalling a module', $context)->once();
        $log->shouldHaveReceived('info')->with('Module uninstalled', [...$context, 'noted' => true])->once();
    }

    public function test_without_asking_a_module_never_turned_on_still_leaves_nothing(): void
    {
        $this->installModule(installed: false);

        $this->uninstall(withoutAsking: true);

        $this->assertNothingLeft();
    }

    private function assertNothingLeft(): void
    {
        $this->assertDatabaseMissing('modules', ['name' => 'game-tables']);
        $this->assertDatabaseEmpty('uninstalled_modules');
        $this->assertSame([], $this->app->make(InactiveModulesInterface::class)->names());
    }

    private function uninstall(bool $deleteData = false, bool $withoutAsking = false): void
    {
        $this->manager()->uninstall(ModuleName::fromString('game-tables'), $deleteData, $withoutAsking);
    }

    private function createTable(string $name): void
    {
        Schema::create($name, static fn (Blueprint $table) => $table->id());
    }

    private function useNotes(UninstalledModulesInterface $notes): void
    {
        $this->app->instance(UninstalledModulesInterface::class, $notes);
        $this->app->forgetInstance(ModuleManagerServiceInterface::class);
    }

    private function manager(): ModuleManagerServiceInterface
    {
        return $this->app->make(ModuleManagerServiceInterface::class);
    }

    private function installModule(string $declares = '', bool $migration = true, bool $installed = true, bool $settings = false, bool $provider = true, string $core = '>=2.0'): void
    {
        $this->writeModule($declares, $migration, $provider, $core);
        ModuleModel::factory()->disabled()->create([
            'name' => 'game-tables',
            'display_name' => 'Mesas de juego',
            'path' => $this->modulesPath.'/game-tables',
            'namespace' => $this->namespace,
            'provider' => 'GameTablesServiceProvider',
            'installed_at' => $installed ? now() : null,
        ]);

        if ($migration && $installed) {
            $this->manager()->migrate(ModuleName::fromString('game-tables'));
        }

        if ($settings) {
            SettingModel::query()->create(['key' => 'module_settings:game-tables', 'value' => '{"notify":"board@example.org"}']);
        }
    }

    private function writeModule(string $declares = '', bool $migration = true, bool $provider = true, string $core = '>=2.0'): void
    {
        $folder = $this->modulesPath.'/game-tables';
        File::ensureDirectoryExists($folder.'/src');
        File::put($folder.'/module.json', json_encode([
            'name' => 'game-tables',
            'displayName' => 'Mesas de juego',
            'version' => '99.0.0', // above whatever this core asks of the module
            'storesUtc' => true,
            'namespace' => $this->namespace,
            'provider' => 'GameTablesServiceProvider',
            'requires' => ['core' => $core],
        ], JSON_THROW_ON_ERROR));

        if ($migration) {
            File::ensureDirectoryExists($folder.'/database/migrations');
            File::put($folder.'/database/migrations/2026_01_01_000001_create_gametables_guests.php', self::MIGRATION);
        }

        if ($provider) {
            File::put($folder.'/src/GameTablesServiceProvider.php', <<<PHP
                <?php

                namespace {$this->namespace};

                class GameTablesServiceProvider extends \\App\\Modules\\ModuleServiceProvider
                {
                    public function moduleName(): string { return 'game-tables'; }

                    {$declares}
                }
                PHP);
        }
    }
}
