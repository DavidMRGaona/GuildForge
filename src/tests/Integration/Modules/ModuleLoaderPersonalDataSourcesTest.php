<?php

declare(strict_types=1);

namespace Tests\Integration\Modules;

use App\Application\Modules\Services\EnabledModulesResolverInterface;
use App\Application\PersonalData\Enums\PersonalDataReadOutcome;
use App\Application\PersonalData\Services\PersonalDataReaderInterface;
use App\Application\PersonalData\Services\PersonalDataSourceRegistryInterface;
use App\Domain\Modules\Entities\Module;
use App\Domain\Modules\Repositories\ModuleRepositoryInterface;
use App\Domain\Modules\ValueObjects\ModuleName;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\ModuleModel;
use App\Modules\ModuleLoader;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Mockery;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\PersonalData\AssertsNoPersonalData;
use Tests\TestCase;

/** Booting a module registers its personal data sources under its name (core#1055) */
final class ModuleLoaderPersonalDataSourcesTest extends TestCase
{
    use AssertsNoPersonalData;
    use LazilyRefreshDatabase;

    private string $modulesPath;

    private string $namespace;

    protected function setUp(): void
    {
        parent::setUp();

        // Unique namespace per test: provider classes cannot be unloaded between tests
        $this->namespace = 'Modules\\PersonalDataBoot'.str_replace('.', '', uniqid('S', true));
        $this->modulesPath = sys_get_temp_dir().'/gf-personal-data-boot-'.bin2hex(random_bytes(8));
        config(['modules.path' => $this->modulesPath]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->modulesPath);
        parent::tearDown();
    }

    public function test_booting_a_module_registers_its_personal_data_sources_under_its_name(): void
    {
        $this->writeModule(withSources: true);

        $this->app->make(ModuleLoader::class)->bootModule($this->module());

        $registration = $this->app->make(PersonalDataSourceRegistryInterface::class)->find('personal-data-boot.participants');
        $this->assertNotNull($registration);
        $this->assertSame('personal-data-boot', $registration->module);
        $this->assertSame($this->namespace.'\\ParticipantsPersonalDataSource', $registration->class);
    }

    public function test_a_module_without_personal_data_sources_registers_none(): void
    {
        $this->writeModule(withSources: false);
        $before = $this->app->make(PersonalDataSourceRegistryInterface::class)->all();

        $this->app->make(ModuleLoader::class)->bootModule($this->module());

        $this->assertEquals($before, $this->app->make(PersonalDataSourceRegistryInterface::class)->all());
        $this->assertSame([], $this->app->make(PersonalDataSourceRegistryInterface::class)->unavailable());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function waysToBreak(): iterable
    {
        yield 'its provider throws while it registers' => ['register'];
        yield 'its personal data hook throws' => ['hook'];
        yield 'its provider class is missing' => ['missing'];
        yield 'it offers sources and says it keeps nothing' => ['contradiction'];
        yield 'it cannot say whether it keeps nothing' => ['declaration'];
    }

    #[DataProvider('waysToBreak')]
    public function test_an_enabled_module_that_did_not_load_fails_every_call_by_name(string $break): void
    {
        $this->writeModule(withSources: true, break: $break);
        $resolver = Mockery::mock(EnabledModulesResolverInterface::class);
        $resolver->shouldReceive('modules')->andReturn([$this->module()]);
        $resolver->shouldReceive('rejected')->andReturn([]);
        $this->app->instance(EnabledModulesResolverInterface::class, $resolver);
        $this->app->forgetInstance(ModuleLoader::class);
        $this->app->forgetScopedInstances();

        // Logs and goes on, as on a site
        $this->app->make(ModuleLoader::class)->boot();

        $reader = $this->app->make(PersonalDataReaderInterface::class);
        $subject = PersonalDataSubject::forEmail('guest@example.org');

        $this->assertSame(['personal-data-boot'], $reader->describe()->failedSources);
        $this->assertSame(['personal-data-boot'], $reader->exportFor($subject)->failedSources);
        $this->assertSame(['personal-data-boot'], $reader->eraseFor($subject)->failedSources);
        $this->assertSame(PersonalDataReadOutcome::Failed, $reader->exportFrom('core.account', $subject)->outcome);
    }

    public function test_a_loaded_module_blocks_nothing(): void
    {
        $this->writeModule(withSources: true);
        $resolver = Mockery::mock(EnabledModulesResolverInterface::class);
        $resolver->shouldReceive('modules')->andReturn([$this->module()]);
        $resolver->shouldReceive('rejected')->andReturn([]);
        $this->app->instance(EnabledModulesResolverInterface::class, $resolver);
        $this->app->forgetInstance(ModuleLoader::class);
        $this->app->forgetScopedInstances();

        $this->app->make(ModuleLoader::class)->boot();

        $result = $this->app->make(PersonalDataReaderInterface::class)->describe();
        $this->assertTrue($result->isRead());
        $this->assertSame([], $result->inactiveModules);
    }

    public function test_a_running_module_without_sources_is_undeclared_until_it_says_it_keeps_nothing(): void
    {
        $reader = $this->bootAsOnASite(break: null);
        $subject = PersonalDataSubject::forEmail('guest@example.org');

        foreach ([$reader->describe(), $reader->exportFor($subject), $reader->eraseFor($subject)] as $result) {
            $this->assertTrue($result->isRead(), 'Named, never blocking.');
            $this->assertSame(['personal-data-boot'], $result->undeclaredModules);
            $this->assertSame([], $result->inactiveModules);
        }
    }

    public function test_a_module_that_says_it_keeps_nothing_is_not_named(): void
    {
        $result = $this->bootAsOnASite(break: 'nothing')->describe();

        $this->assertTrue($result->isRead());
        $this->assertSame([], $result->undeclaredModules);
    }

    public function test_a_module_that_breaks_while_booting_is_not_said_to_be_running(): void
    {
        $this->bootAsOnASite(break: 'register');

        $this->assertSame([], $this->app->make(PersonalDataSourceRegistryInterface::class)->undeclaredModules());
    }

    /**
     * Fails closed by type: what a column is called decides nothing in its favour.
     */
    public function test_saying_nothing_is_kept_is_checked_against_every_column(): void
    {
        $this->bootAsOnASite(break: 'nothing');
        $this->writeMigration("Schema::create('pdb_boxes', function (Blueprint \$table): void {}); Schema::create('pdb_things', function (Blueprint \$table): void {});");
        Schema::create('pdb_boxes', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
        });
        Schema::create('pdb_things', static function (Blueprint $table): void {
            $table->id();
            // Nothing about anybody: another thing of the module or of the core, dates, flags, amounts
            $table->foreignUuid('box_id')->constrained('pdb_boxes');
            $table->foreignUuid('event_id')->constrained('events');
            $table->boolean('is_open');
            $table->integer('position');
            $table->decimal('price');
            $table->timestamps();
            // Anything else needs its reason
            $table->foreignUuid('keeper')->constrained('users');
            $table->uuid('giver_id');
            $table->unsignedBigInteger('booker_id');
            $table->nullableMorphs('subject');
            $table->string('ip_hash');
            $table->string('iban');
            $table->text('body');
            $table->json('layout');
            $table->date('birth_date');
            $table->bigInteger('phone');
        });
        $needed = ['keeper', 'giver_id', 'booker_id', 'subject_type', 'subject_id', 'ip_hash', 'iban', 'body', 'layout', 'birth_date', 'phone'];

        $message = $this->refusal([]);
        foreach ($needed as $column) {
            $this->assertStringContainsString('pdb_things.'.$column, $message);
        }
        foreach (['pdb_things.id', 'pdb_boxes.id', 'box_id', 'event_id', 'is_open', 'position', 'price', 'created_at'] as $column) {
            $this->assertStringNotContainsString($column, $message);
        }

        $reasons = array_fill_keys(array_map(static fn (string $column): string => 'pdb_things.'.$column, $needed), 'Written by the site, about nobody');
        $this->assertModuleKeepsNoPersonalData('personal-data-boot', $reasons);
        $this->assertStringContainsString('reason', $this->refusal([...$reasons, 'pdb_things.body' => ' ']));
        $this->assertStringContainsString('pdb_things.gone', $this->refusal([...$reasons, 'pdb_things.gone' => 'Old']));
    }

    public function test_an_account_as_the_primary_key_needs_its_reason(): void
    {
        $this->bootAsOnASite(break: 'nothing');
        $this->writeMigration("Schema::create('pdb_marks', function (Blueprint \$table): void {});");
        Schema::create('pdb_marks', static function (Blueprint $table): void {
            $table->uuid('holder')->primary();
        });

        $this->assertStringContainsString('pdb_marks.holder', $this->refusal([]));
    }

    /**
     * Numbers and dates that are somebody's, and the ones that only look like it (core#1070).
     */
    public function test_numbers_and_dates_about_a_person_need_their_reason(): void
    {
        $this->bootAsOnASite(break: 'nothing');
        $this->writeMigration("Schema::create('pdb_numbers', function (Blueprint \$table): void {});");
        $needed = ['member_number', 'owner', 'owner_number', 'assigned_to', 'tel', 'home_tel', 'postal_code', 'postalcode', 'postcode', 'zip', 'zip_code', 'dob', 'lat', 'home_lng', 'lon', 'age', 'player_age', 'latitude', 'home_longitude', 'passport', 'passport_number'];
        $harmless = ['page', 'pages', 'image_count', 'language', 'storage', 'percentage', 'average', 'min_age', 'max_age', 'minimum_age', 'age_limit', 'hotel', 'telemetry', 'latency', 'flat', 'long', 'colon', 'unzipped', 'number', 'member_count', 'reborn', 'downer', 'assigned_total'];
        Schema::create('pdb_numbers', static function (Blueprint $table) use ($needed, $harmless): void {
            $table->id();
            $table->date('born_on');
            foreach ([...$needed, ...$harmless] as $column) {
                $table->integer($column);
            }
        });

        $named = explode(', ', rtrim(trim(explode('reason: ', explode("\n", $this->refusal([]))[0])[1]), '.'));

        $this->assertEqualsCanonicalizing(array_map(static fn (string $column): string => 'pdb_numbers.'.$column, ['born_on', ...$needed]), $named);
    }

    public function test_an_own_id_that_is_somebody_elses_needs_its_reason(): void
    {
        $this->bootAsOnASite(break: 'nothing');
        $this->writeMigration("Schema::create('pdb_extras', function (Blueprint \$table): void {}); Schema::create('pdb_copies', function (Blueprint \$table): void {}); Schema::create('pdb_plain', function (Blueprint \$table): void {});");
        // One row per account, with the account's id as its own
        Schema::create('pdb_extras', static function (Blueprint $table): void {
            $table->foreignUuid('id')->primary()->constrained('users');
        });
        // An `id` that does not identify the row is somebody's
        Schema::create('pdb_copies', static function (Blueprint $table): void {
            $table->uuid('id');
            $table->unsignedInteger('position')->primary();
        });
        Schema::create('pdb_plain', static function (Blueprint $table): void {
            $table->id();
        });

        $message = $this->refusal([]);

        $this->assertStringContainsString('pdb_extras.id', $message);
        $this->assertStringContainsString('pdb_copies.id', $message);
        $this->assertStringNotContainsString('pdb_plain', $message);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function migrationsThatCannotBeChecked(): iterable
    {
        yield 'a table without a literal name' => ['Schema::create(self::TABLE, function (Blueprint $table): void {});', '2026_01_01_000001_things'];
        yield 'a table that is not there' => ["Schema::create('pdb_never_migrated', function (Blueprint \$table): void {});", 'pdb_never_migrated'];
        yield 'a table of somebody else' => ["Schema::table('events', function (Blueprint \$table): void {});", 'events'];
        yield 'raw SQL' => ["DB::statement('CREATE TABLE pdb_raw (id int)');", '2026_01_01_000001_things'];
        yield 'raw SQL in a variable' => ['DB::unprepared($sql);', '2026_01_01_000001_things'];
        yield 'a renamed table' => ["Schema::rename('pdb_old', 'pdb_new');", '2026_01_01_000001_things'];
        yield 'a renamed table on its blueprint' => ["Schema::table('events', function (Blueprint \$table): void { \$table->rename('pdb_new'); });", '2026_01_01_000001_things'];
        yield 'something else altogether' => ['(new SomewhereElse)->up();', '2026_01_01_000001_things'];
    }

    #[DataProvider('migrationsThatCannotBeChecked')]
    public function test_what_cannot_be_checked_needs_its_reason(string $statement, string $named): void
    {
        $this->bootAsOnASite(break: 'nothing');
        $this->writeMigration($statement);

        $this->assertStringContainsString($named, $this->refusal([]));
    }

    public function test_a_module_without_migrations_says_so(): void
    {
        $this->bootAsOnASite(break: 'nothing');

        $this->assertStringContainsString('migrations', $this->refusal([]));
        $this->assertModuleKeepsNoPersonalData('personal-data-boot', ['migrations' => 'It only draws a page']);
    }

    /**
     * @param  array<string, string>  $exceptions
     */
    private function refusal(array $exceptions): string
    {
        try {
            $this->assertModuleKeepsNoPersonalData('personal-data-boot', $exceptions);
        } catch (AssertionFailedError $failure) {
            return $failure->getMessage();
        }

        $this->fail('The assertion was expected to refuse the module.');
    }

    private function writeMigration(string $statement): void
    {
        $folder = $this->modulesPath.'/personal-data-boot/database/migrations';
        File::ensureDirectoryExists($folder);
        File::put($folder.'/2026_01_01_000001_things.php', "<?php\n\n".$statement."\n");
    }

    public function test_a_module_disabled_while_this_process_still_runs_it_is_named_once(): void
    {
        $reader = $this->bootAsOnASite(break: null);
        ModuleModel::query()->where('name', 'personal-data-boot')->update(['status' => 'disabled']);

        $result = $reader->describe();

        $this->assertSame(['personal-data-boot'], $result->inactiveModules);
        $this->assertSame([], $result->undeclaredModules);
    }

    private function bootAsOnASite(?string $break): PersonalDataReaderInterface
    {
        $this->writeModule(withSources: false, break: $break);
        $resolver = Mockery::mock(EnabledModulesResolverInterface::class);
        $resolver->shouldReceive('modules')->andReturn([$this->module()]);
        $resolver->shouldReceive('rejected')->andReturn([]);
        $this->app->instance(EnabledModulesResolverInterface::class, $resolver);
        $this->app->forgetInstance(ModuleLoader::class);
        $this->app->forgetScopedInstances();
        $this->app->make(ModuleLoader::class)->boot();

        return $this->app->make(PersonalDataReaderInterface::class);
    }

    private function declaration(string $body): string
    {
        return <<<PHP


    public function keepsNoPersonalData(): bool
    {
        {$body}
    }
PHP;
    }

    private function module(): Module
    {
        $module = $this->app->make(ModuleRepositoryInterface::class)->findByName(ModuleName::fromString('personal-data-boot'));
        $this->assertNotNull($module);

        return $module;
    }

    private function writeModule(bool $withSources, ?string $break = null): void
    {
        File::ensureDirectoryExists($this->modulesPath.'/personal-data-boot/src');

        $hook = $withSources ? <<<'PHP'

    public function registerPersonalDataSources(): array
    {
        return [ParticipantsPersonalDataSource::class];
    }
PHP : '';

        $hook = match ($break) {
            'register' => $hook.<<<'PHP'


    public function register(): void
    {
        throw new \RuntimeException('The module could not boot.');
    }
PHP,
            'hook' => str_replace('return [ParticipantsPersonalDataSource::class];', "throw new \\RuntimeException('No sources today.');", $hook),
            'contradiction' => $hook.$this->declaration('return true;'),
            'nothing' => $this->declaration('return true;'),
            'declaration' => $this->declaration("throw new \\RuntimeException('No answer today.');"),
            default => $hook,
        };

        File::put($this->modulesPath.'/personal-data-boot/src/PersonalDataBootServiceProvider.php', <<<PHP
<?php

namespace {$this->namespace};

use App\\Modules\\ModuleServiceProvider;

class PersonalDataBootServiceProvider extends ModuleServiceProvider
{
    public function moduleName(): string
    {
        return 'personal-data-boot';
    }
{$hook}
}
PHP);

        File::put($this->modulesPath.'/personal-data-boot/src/ParticipantsPersonalDataSource.php', <<<PHP
<?php

namespace {$this->namespace};

use Tests\\Support\\PersonalData\\FakePersonalDataSource;

class ParticipantsPersonalDataSource extends FakePersonalDataSource
{
    public function __construct()
    {
        parent::__construct('personal-data-boot.participants');
    }
}
PHP);

        ModuleModel::factory()->enabled()->create([
            'name' => 'personal-data-boot',
            'path' => $this->modulesPath.'/personal-data-boot',
            'namespace' => $this->namespace,
            'provider' => $break === 'missing' ? 'GoneServiceProvider' : 'PersonalDataBootServiceProvider',
            'installed_at' => now(),
        ]);
    }
}
