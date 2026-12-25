<?php

declare(strict_types=1);

namespace Tests\Feature\Console\Legal;

use App\Application\Legal\Services\PolicyPiecesKeepRunnerInterface;
use App\Domain\Modules\Events\ModuleUpdated;
use App\Domain\Modules\ValueObjects\ModuleName;
use App\Domain\Updates\Events\ModuleUpdateCompleted;
use App\Infrastructure\Legal\Kept\ProcessPolicyPiecesKeepRunner;
use App\Infrastructure\Persistence\Eloquent\Models\KeptPolicyPiecesModel;
use App\Infrastructure\Persistence\Eloquent\Models\ModuleModel;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Legal\FakePolicyPiecesKeepRunner;
use Tests\Support\Legal\WritesPolicyModules;
use Tests\TestCase;

final class KeepPolicyPiecesCommandTest extends TestCase
{
    use LazilyRefreshDatabase;
    use WritesPolicyModules;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useModulesFolder();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->modulesPath);
        parent::tearDown();
    }

    public function test_it_runs_every_day(): void
    {
        $this->assertTrue(collect(app(Schedule::class)->events())->contains(
            static fn (Event $event): bool => str_contains($event->command ?? '', 'privacy-policy:keep-pieces')
                && $event->expression === '0 0 * * *'
        ));
    }

    /**
     * Each in a process of its own: one whose code ends it never leaves the others without their copy.
     */
    public function test_the_daily_review_asks_every_module_turned_on_once_even_when_one_fails(): void
    {
        foreach (['first', 'second', 'third'] as $name) {
            ModuleModel::factory()->disabled()->create(['name' => $name, 'installed_at' => now()]);
        }

        ModuleModel::factory()->disabled()->create(['name' => 'never-on', 'installed_at' => null]);
        $runner = new FakePolicyPiecesKeepRunner(static fn (string $module): bool => $module !== 'first');
        $this->app->instance(PolicyPiecesKeepRunnerInterface::class, $runner);

        $this->artisanCommand('privacy-policy:keep-pieces')
            ->expectsOutputToContain('Could not be asked: first')
            ->assertFailed();

        $this->assertSame(['first', 'second', 'third'], $runner->modules);
    }

    public function test_it_keeps_what_one_module_says_here_and_tells_what_came_of_it(): void
    {
        $this->turnOn();

        foreach (['another' => 'another: not_installed', 'book-club' => 'book-club: kept'] as $module => $line) {
            $this->artisanCommand('privacy-policy:keep-pieces', ['module' => $module])->expectsOutput($line)->assertSuccessful();
        }

        $this->assertSame('1.0.0', KeptPolicyPiecesModel::query()->sole()->version);
        $this->artisanCommand('privacy-policy:keep-pieces', ['module' => 'book-club'])->expectsOutput('book-club: unchanged');
    }

    public function test_a_module_that_cannot_be_read_is_told_with_its_reason_and_never_its_words(): void
    {
        $this->turnOn(pieces: 'public function uses(): array { throw new \RuntimeException("private words"); }');
        $log = Log::spy();

        $this->artisanCommand('privacy-policy:keep-pieces', ['module' => 'book-club'])->expectsOutput('book-club: refused (build)')->assertSuccessful();

        $log->shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context = []): bool => ($context['module'] ?? null) === 'book-club'
            && ($context['reason'] ?? null) === 'build'
            && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'private words'));
    }

    /**
     * @return iterable<string, array{object}>
     */
    public static function updates(): iterable
    {
        yield 'from a ZIP' => [new ModuleUpdated('book-club', '1.0.0', '1.1.0', '/modules/book-club')];
        yield 'from the panel, once nothing can undo it' => [new ModuleUpdateCompleted('book-club', '1.0.0', '1.1.0')];
    }

    #[DataProvider('updates')]
    public function test_an_updated_module_is_asked_in_a_new_process(object $event): void
    {
        $runner = new FakePolicyPiecesKeepRunner;
        $this->app->instance(PolicyPiecesKeepRunnerInterface::class, $runner);

        event($event);

        $this->assertSame(['book-club'], $runner->modules);
    }

    public function test_the_process_is_started_for_the_module_and_its_failure_never_stops_the_change(): void
    {
        Process::fake(['*' => Process::result(errorOutput: 'no', exitCode: 1)]);
        $log = Log::spy();

        $this->assertFalse((new ProcessPolicyPiecesKeepRunner)->keep('book-club'));

        Process::assertRan(static fn (PendingProcess $process): bool => is_array($process->command)
            && array_slice($process->command, 2) === ['privacy-policy:keep-pieces', 'book-club', '--no-interaction']);
        $log->shouldHaveReceived('warning')->once();

        Process::fake(static fn () => throw new RuntimeException('no process'));
        $this->assertFalse((new ProcessPolicyPiecesKeepRunner)->keep('book-club'));
        $log->shouldHaveReceived('warning')->twice();
    }

    private function turnOn(?string $pieces = null): void
    {
        $this->writeModule('1.0.0', pieces: $pieces);
        $this->manager()->discover();
        $this->manager()->enable(ModuleName::fromString('book-club'));
        $this->startAgain();
    }
}
