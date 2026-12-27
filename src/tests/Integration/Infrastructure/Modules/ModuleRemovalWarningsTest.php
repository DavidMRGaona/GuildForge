<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\Modules;

use App\Application\Modules\DTOs\ModuleRemovalWarningsDTO;
use App\Application\Modules\Services\ModuleManagerServiceInterface;
use App\Application\Modules\Services\ModuleRemovalWarningsInterface;
use App\Domain\Modules\Enums\ModuleRemoval;
use App\Domain\Modules\ValueObjects\ModuleName;
use App\Infrastructure\Persistence\Eloquent\Models\ModuleModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\WritesModuleFiles;
use Tests\TestCase;

/**
 * What a module leaves pending or takes with it, asked before turning it off or uninstalling it (core#1379).
 */
final class ModuleRemovalWarningsTest extends TestCase
{
    use LazilyRefreshDatabase;
    use WritesModuleFiles;

    private const string WARNS = 'public function warningsBeforeRemoval(\App\Domain\Modules\Enums\ModuleRemoval $removal): array { return [\'Texto\']; }';

    protected function tearDown(): void
    {
        $this->deleteWrittenModules();

        parent::tearDown();
    }

    public function test_a_module_that_says_nothing_has_no_warnings(): void
    {
        $this->installModuleOnDisk('newsletter', '');

        $this->assertEquals(ModuleRemovalWarningsDTO::of([]), $this->ask('newsletter'));
    }

    /** Turned off is how it is uninstalled: it answers without being started, in its own words */
    public function test_a_module_that_is_off_answers_with_its_own_translations_and_without_being_started(): void
    {
        $this->installModuleOnDisk('newsletter', <<<'PHP'
            public function warningsBeforeRemoval(\App\Domain\Modules\Enums\ModuleRemoval $removal): array
            {
                return [__('newsletter::messages.pending_'.$removal->value, ['count' => 3])];
            }
            PHP, messages: ['pending_disable' => 'Quedan :count por borrar.', 'pending_uninstall_deleting_data' => 'Se pierden :count.']);

        $this->assertSame(['Quedan 3 por borrar.'], $this->ask('newsletter')->texts);
        $this->assertSame(['Se pierden 3.'], $this->ask('newsletter', ModuleRemoval::UninstallDeletingData)->texts);
    }

    public function test_the_texts_are_kept_to_a_few_plain_lines(): void
    {
        $this->installModuleOnDisk('newsletter', <<<'PHP'
            public function warningsBeforeRemoval(\App\Domain\Modules\Enums\ModuleRemoval $removal): array
            {
                return ["  Dos\n líneas ", '', str_repeat('a', 900), ...array_fill(0, 20, 'otra')];
            }
            PHP);

        $warnings = $this->ask('newsletter');

        $this->assertTrue($warnings->checked);
        $this->assertCount(ModuleRemovalWarningsDTO::MAX_TEXTS, $warnings->texts);
        $this->assertSame('Dos líneas', $warnings->texts[0]);
        $this->assertSame(ModuleRemovalWarningsDTO::MAX_LENGTH, mb_strlen($warnings->texts[1]));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function brokenAnswers(): iterable
    {
        yield 'it throws' => ["throw new \\RuntimeException('secret of ana@example.org');", '>=2.0'];
        yield 'it fails as PHP does' => ['return $this->missing();', '>=2.0'];
        yield 'something that is not a text' => ['return [3];', '>=2.0'];
        yield 'a text that cannot be read' => ['return ["Quedan \\xB1 3"];', '>=2.0'];
        yield 'a table that is not there' => ["return [(string) \\Illuminate\\Support\\Facades\\DB::table('newsletter_missing')->count()];", '>=2.0'];
        yield 'it cannot run on this core' => ["return ['Texto'];", '>=900.0'];
    }

    /** It never stops anybody: they are told that nobody could check */
    #[DataProvider('brokenAnswers')]
    public function test_an_answer_that_cannot_be_had_is_told_apart_from_no_warnings(string $body, string $core): void
    {
        $log = Log::spy();
        $this->installModuleOnDisk('newsletter', "public function warningsBeforeRemoval(\\App\\Domain\\Modules\\Enums\\ModuleRemoval \$removal): array { {$body} }", core: $core);

        $this->assertEquals(ModuleRemovalWarningsDTO::unchecked(), $this->ask('newsletter'));
        $this->assertSame(1, ModuleModel::query()->count(), 'Whoever asks goes on using the database');

        $log->shouldNotHaveReceived('warning', static fn (string $message, array $context = []): bool => str_contains($message.json_encode($context), 'ana@example.org'));
    }

    public function test_what_can_be_read_is_told_even_when_the_rest_cannot(): void
    {
        $this->installModuleOnDisk('newsletter', 'public function warningsBeforeRemoval(\App\Domain\Modules\Enums\ModuleRemoval $removal): array { return ["Quedan 3", "\xB1", " "]; }');

        $warnings = $this->ask('newsletter');

        $this->assertSame(['Quedan 3'], $warnings->texts);
        $this->assertFalse($warnings->checked);
    }

    /** It is only a question: whatever the module does while it answers is undone */
    public function test_asking_changes_nothing(): void
    {
        $this->installModuleOnDisk('newsletter', <<<'PHP'
            public function warningsBeforeRemoval(\App\Domain\Modules\Enums\ModuleRemoval $removal): array
            {
                \Illuminate\Support\Facades\DB::beginTransaction();
                \App\Infrastructure\Persistence\Eloquent\Models\ModuleModel::query()->update(['display_name' => 'Otro']);

                return ['Texto'];
            }
            PHP);
        $level = DB::transactionLevel();

        $this->assertSame(['Texto'], $this->ask('newsletter')->texts);

        $this->assertSame($level, DB::transactionLevel());
        $this->assertSame('Newsletter', ModuleModel::query()->value('display_name'));
    }

    /** What it does in transactions of its own is undone with them, and what waits for the commit never runs */
    public function test_a_module_that_uses_transactions_to_answer_changes_nothing_either(): void
    {
        $this->installModuleOnDisk('newsletter', <<<'PHP'
            public function warningsBeforeRemoval(\App\Domain\Modules\Enums\ModuleRemoval $removal): array
            {
                return \Illuminate\Support\Facades\DB::transaction(function (): array {
                    \App\Infrastructure\Persistence\Eloquent\Models\ModuleModel::query()->update(['display_name' => 'Otro']);
                    \Illuminate\Support\Facades\DB::afterCommit(static fn () => config(['newsletter_ran' => true]));

                    return ['Texto'];
                });
            }
            PHP);
        $level = DB::transactionLevel();

        $this->assertSame(['Texto'], $this->ask('newsletter')->texts);
        DB::transaction(static fn (): bool => true); // whoever asked goes on, and commits

        $this->assertSame($level, DB::transactionLevel());
        $this->assertSame('Newsletter', ModuleModel::query()->value('display_name'));
        $this->assertNull(config('newsletter_ran'));
    }

    /** One that waits for a row somebody holds must not keep a module from being turned off */
    public function test_one_that_waits_for_a_lock_gives_up_and_the_limits_end_with_the_question(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Only PostgreSQL has these limits');
        }

        $this->installModuleOnDisk('newsletter', <<<'PHP'
            public function warningsBeforeRemoval(\App\Domain\Modules\Enums\ModuleRemoval $removal): array
            {
                if ($removal === \App\Domain\Modules\Enums\ModuleRemoval::Disable) {
                    \Illuminate\Support\Facades\DB::select('select pg_advisory_xact_lock(1379)');
                }

                return [\Illuminate\Support\Facades\DB::selectOne('show statement_timeout')->statement_timeout];
            }
            PHP);
        $limits = fn (): array => [DB::scalar('show lock_timeout'), DB::scalar('show statement_timeout')];
        $before = $limits();
        config(['database.connections.somebody_else' => config('database.connections.'.config('database.default'))]);

        try {
            DB::connection('somebody_else')->select('select pg_advisory_lock(1379)');
            $start = microtime(true);

            $this->assertFalse($this->ask('newsletter')->checked);
            $this->assertLessThan(4.0, microtime(true) - $start);
        } finally {
            DB::purge('somebody_else');
        }

        $this->assertSame(['5s'], $this->ask('newsletter', ModuleRemoval::UninstallKeepingData)->texts);
        $this->assertSame($before, $limits());
    }

    public function test_a_module_without_its_files_could_not_be_checked(): void
    {
        ModuleModel::factory()->enabled()->create(['name' => 'gone', 'installed_at' => now()]);

        $this->assertFalse($this->ask('gone')->checked);
    }

    public function test_a_module_never_turned_on_has_nothing_pending(): void
    {
        ModuleModel::factory()->disabled()->create(['name' => 'found', 'installed_at' => null]);

        $this->assertEquals(ModuleRemovalWarningsDTO::of([]), $this->ask('found'));
    }

    /** Nothing of it ever ran, so not even one that cannot run here leaves a doubt */
    public function test_a_module_just_discovered_is_not_asked(): void
    {
        $this->installModuleOnDisk('newsletter', self::WARNS, core: '>=900.0', installed: false, table: 'newsletter_pending');

        $this->assertEquals(ModuleRemovalWarningsDTO::of([]), $this->ask('newsletter', ModuleRemoval::UninstallDeletingData));
    }

    /** Uninstalled keeping its data and put back only to delete it: what was pending is still there */
    public function test_a_module_put_back_over_its_data_is_asked(): void
    {
        $manager = $this->app->make(ModuleManagerServiceInterface::class);
        $this->installModuleOnDisk('newsletter', self::WARNS, table: 'newsletter_pending');
        $manager->migrate(new ModuleName('newsletter'));
        $manager->uninstall(new ModuleName('newsletter'));
        $this->installModuleOnDisk('newsletter', self::WARNS, installed: false, table: 'newsletter_pending');

        $this->assertSame(['Texto'], $this->ask('newsletter', ModuleRemoval::UninstallDeletingData)->texts);
    }

    private function ask(string $name, ModuleRemoval $removal = ModuleRemoval::Disable): ModuleRemovalWarningsDTO
    {
        $module = $this->app->make(ModuleManagerServiceInterface::class)->find(new ModuleName($name));
        $this->assertNotNull($module);

        return $this->app->make(ModuleRemovalWarningsInterface::class)->of($module, $removal);
    }
}
