<?php

declare(strict_types=1);

namespace Tests\Feature\Legal;

use App\Application\Legal\DTOs\PolicyAssemblyDTO;
use App\Application\Legal\Services\PolicyAssemblyRunnerInterface;
use App\Application\Legal\Services\SharedPolicyAssemblyInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Modules\Events\ModuleDisabled;
use App\Domain\Modules\Events\ModuleEnabled;
use App\Domain\Modules\Events\ModuleUninstalled;
use App\Domain\Modules\Events\ModuleUpdated;
use App\Domain\Updates\Events\ModuleUpdateCompleted;
use App\Infrastructure\Legal\Policy\PolicyAssemblyOutput;
use App\Infrastructure\Modules\Listeners\ForgetAssembledPolicyOnModuleChange;
use Closure;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;
use Tests\Support\Legal\InProcessPolicyAssemblyRunner;
use Tests\TestCase;

/**
 * One process at a time for the whole site, and its answer for everybody during a few seconds (core#1286).
 */
final class SharedPolicyAssemblyTest extends TestCase
{
    use LazilyRefreshDatabase;

    private InProcessPolicyAssemblyRunner $runner;

    /**
     * @param  (Closure(): ?PolicyAssemblyDTO)|null  $assemble
     */
    private function shared(?Closure $assemble = null): SharedPolicyAssemblyInterface
    {
        $this->runner = new InProcessPolicyAssemblyRunner($assemble ?? static fn (): PolicyAssemblyDTO => new PolicyAssemblyDTO('<p>Montada</p>', [], [], []));
        $this->app->instance(PolicyAssemblyRunnerInterface::class, $this->runner);

        return $this->app->make(SharedPolicyAssemblyInterface::class);
    }

    public function test_an_answer_serves_everybody_for_a_few_seconds(): void
    {
        $this->freezeSecond();
        $shared = $this->shared();

        $first = $shared->get();
        $this->travel(9)->seconds();
        $this->assertSame($first->assembly?->fingerprint(), $shared->get()->assembly?->fingerprint());
        $this->assertSame(1, $this->runner->runs);

        $this->travel(2)->seconds();
        $shared->get();
        $this->assertSame(2, $this->runner->runs);
    }

    public function test_a_failure_is_not_tried_again_at_once_either(): void
    {
        $shared = $this->shared(static fn (): null => null);

        $this->assertNull($shared->get()->assembly);
        $answer = $shared->get();
        $this->assertNull($answer->assembly);
        $this->assertFalse($answer->busy);
        $this->assertSame(1, $this->runner->runs);
    }

    public function test_whoever_asks_for_a_new_one_gets_it(): void
    {
        $shared = $this->shared();
        $shared->get();
        $this->travel(1)->second();

        $shared->get(again: true);

        $this->assertSame(2, $this->runner->runs);
    }

    public function test_while_one_is_running_nobody_starts_another(): void
    {
        $during = [];
        $shared = $this->shared(function () use (&$during): PolicyAssemblyDTO {
            $shared = $this->app->make(SharedPolicyAssemblyInterface::class);
            $during = [$shared->get()->busy, $shared->get(again: true)->busy, $shared->get(waitSeconds: 1)->busy];

            return new PolicyAssemblyDTO('<p>Montada</p>', [], [], []);
        });

        $this->assertNotNull($shared->get()->assembly);
        $this->assertSame([true, true, true], $during);
        $this->assertSame(1, $this->runner->runs);
        $this->assertTrue(Cache::lock('legal_policy_assembly:lock', 1)->get(), 'The lock is given back');
    }

    public function test_whoever_waited_takes_what_the_other_one_got(): void
    {
        $shared = $this->shared();
        $other = Cache::lock('legal_policy_assembly:lock', 60);
        $other->get();
        Sleep::fake();
        Sleep::whenFakingSleep(static function () use ($other): void {
            Cache::put('legal_policy_assembly:last', ['at' => now()->getPreciseTimestamp(3) / 1000, 'line' => PolicyAssemblyOutput::toLine(new PolicyAssemblyDTO('<p>De otra persona</p>', [], [], []))]);
            $other->release();
        });

        $this->assertSame('<p>De otra persona</p>', $shared->get(waitSeconds: 10)->assembly?->html);
        $this->assertSame(0, $this->runner->runs);
    }

    /**
     * @return array<string, array{Closure(): mixed}>
     */
    public static function changes(): array
    {
        return [
            'a change of any module' => [static fn () => app(ForgetAssembledPolicyOnModuleChange::class)->handle(new stdClass)],
            'other settings' => [static fn () => app(SettingsServiceInterface::class)->set('module_settings:forum', '{"a":1}')],
        ];
    }

    /**
     * @param  Closure(): mixed  $change
     */
    #[DataProvider('changes')]
    public function test_what_was_put_together_before_a_module_changed_serves_nobody(Closure $change): void
    {
        $shared = $this->shared();
        $assembly = $shared->get()->assembly;
        app(SettingsServiceInterface::class)->set('legal_entity_name', 'Nada que ver');
        $shared->get();
        $this->assertSame(1, $this->runner->runs);

        $change();
        $shared->get();

        $this->assertSame(2, $this->runner->runs);
        $this->assertNotNull($shared->find((string) $assembly?->fingerprint()), 'The one on somebody\'s screen is still found');
    }

    public function test_it_hears_of_every_change_of_a_module(): void
    {
        Event::fake();

        foreach ([ModuleEnabled::class, ModuleDisabled::class, ModuleUpdated::class, ModuleUpdateCompleted::class, ModuleUninstalled::class] as $event) {
            Event::assertListening($event, ForgetAssembledPolicyOnModuleChange::class);
        }
    }

    public function test_one_that_was_running_when_a_module_changed_serves_nobody_either(): void
    {
        $shared = $this->shared(function (): PolicyAssemblyDTO {
            if ($this->runner->runs === 1) {
                $this->app->make(SharedPolicyAssemblyInterface::class)->forget();
            }

            return new PolicyAssemblyDTO('<p>Montada</p>', [], [], []);
        });

        $shared->get();
        $this->travel(1)->second();
        $shared->get();

        $this->assertSame(2, $this->runner->runs);
    }

    public function test_the_lock_is_given_back_when_something_fails(): void
    {
        $shared = $this->shared(static fn (): never => throw new RuntimeException('down'));

        $this->assertNull($shared->get()->assembly);
        $this->assertTrue(Cache::lock('legal_policy_assembly:lock', 1)->get());
    }

    public function test_one_is_found_by_its_fingerprint_for_a_while_and_nothing_else_is(): void
    {
        $shared = $this->shared();
        $assembly = $shared->get()->assembly;
        $this->assertNotNull($assembly);

        $this->assertSame('<p>Montada</p>', $shared->find($assembly->fingerprint())?->html);
        $this->assertNull($shared->find('another'));
        $this->travel(11)->minutes();
        $this->assertNull($shared->find($assembly->fingerprint()));
    }

    public function test_without_a_cache_it_is_a_failure_and_never_an_error(): void
    {
        $shared = $this->shared();
        Cache::shouldReceive('get')->andThrow(new RuntimeException('down'));

        $answer = $shared->get();

        $this->assertNull($answer->assembly);
        $this->assertFalse($answer->busy);
        $this->assertNull($shared->find('x'));
        $this->assertSame(0, $this->runner->runs);
    }
}
