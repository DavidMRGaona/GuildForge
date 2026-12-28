<?php

declare(strict_types=1);

namespace Tests\Feature\Legal;

use App\Application\Legal\DTOs\PolicyAssemblyDTO;
use App\Application\Legal\DTOs\PolicyChangeDTO;
use App\Application\Legal\DTOs\PolicyGapDTO;
use App\Application\Legal\DTOs\PolicyModuleTextDTO;
use App\Application\Legal\Services\AppliedPolicyReviewInterface;
use App\Application\Legal\Services\AssembledPolicyInterface;
use App\Application\Legal\Services\LegalTextStoreInterface;
use App\Application\Legal\Services\PolicyAssemblyRunnerInterface;
use App\Domain\Legal\Enums\PolicyGapReason;
use App\Domain\Legal\Enums\PolicyTextOrigin;
use App\Infrastructure\Legal\Jobs\ReviewAppliedPolicyJob;
use Closure;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\Legal\InProcessPolicyAssemblyRunner;
use Tests\TestCase;

/**
 * The checks of the applied privacy policy on a real queue (core#1287): what waits, what is asked for meanwhile and what
 * is tried again.
 */
final class ReviewAppliedPolicyJobTest extends TestCase
{
    use LazilyRefreshDatabase;

    /** @var Closure(): ?PolicyAssemblyDTO what the process answers, looked at each time */
    private Closure $answer;

    protected function setUp(): void
    {
        parent::setUp();

        config(['queue.default' => 'database']);
        $this->freezeSecond();
        $this->answer = static fn (): PolicyAssemblyDTO => self::policy();
        $this->app->instance(PolicyAssemblyRunnerInterface::class, new InProcessPolicyAssemblyRunner(fn (): PolicyAssemblyDTO => ($this->answer)()));
        $state = $this->app->make(LegalTextStoreInterface::class)->privacyPolicy()->fingerprint();
        $this->assertNull($this->app->make(AssembledPolicyInterface::class)->apply(self::policy()->fingerprint(), $state, true, null)->reason);
        DB::table('jobs')->delete();
        // Later than the answer that was applied, which would do for a few seconds
        $this->travel(1)->minutes();
    }

    /**
     * @param  array<string, string>  $modules
     * @param  list<string>  $unreadable
     */
    private static function policy(array $modules = ['forum' => 'Foro'], array $unreadable = []): PolicyAssemblyDTO
    {
        $texts = [];

        foreach ($modules as $module => $text) {
            $texts[] = new PolicyModuleTextDTO($module, PolicyTextOrigin::Own, '1.0.0', hash('sha256', $text));
        }

        $gaps = array_map(static fn (string $module): PolicyGapDTO => new PolicyGapDTO($module, PolicyGapReason::Unreadable, false), $unreadable);

        return new PolicyAssemblyDTO('<p>Política</p><p>'.implode('</p><p>', $modules).'</p>', $gaps, [], [], moduleTexts: $texts, coreTexts: ['base' => 'a']);
    }

    private function work(): void
    {
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--tries' => 3]);
    }

    private function waiting(): int
    {
        return DB::table('jobs')->count();
    }

    /**
     * @return list<string>
     */
    private function told(): array
    {
        return array_map(static fn (PolicyChangeDTO $change): string => $change->kind->value.' '.$change->module, $this->app->make(AppliedPolicyReviewInterface::class)->status()->changes);
    }

    public function test_several_changes_are_one_check_that_sees_the_last_of_them(): void
    {
        ReviewAppliedPolicyJob::ask();
        $this->travel(50)->seconds();
        ReviewAppliedPolicyJob::ask();
        $this->answer = static fn (): PolicyAssemblyDTO => self::policy(['contacts' => 'Contactos', 'forum' => 'Foro', 'surveys' => 'Encuestas']);
        $this->assertSame(1, $this->waiting());

        $this->travel(10)->seconds();
        $this->work();

        $this->assertSame(['module_added contacts', 'module_added surveys'], $this->told());
        $this->assertSame(0, $this->waiting());
    }

    public function test_a_change_that_comes_during_a_check_asks_for_another_one(): void
    {
        ReviewAppliedPolicyJob::ask();
        $this->answer = static function (): PolicyAssemblyDTO {
            ReviewAppliedPolicyJob::ask();

            return self::policy(['forum' => 'Foro', 'surveys' => 'Encuestas']);
        };
        $this->travel(1)->minutes();
        $this->work();
        $this->assertSame(1, $this->waiting());

        $this->answer = static fn (): PolicyAssemblyDTO => self::policy(['contacts' => 'Contactos', 'forum' => 'Foro', 'surveys' => 'Encuestas']);
        $this->travel(1)->minutes();
        $this->work();

        $this->assertSame(['module_added contacts', 'module_added surveys'], $this->told());
    }

    public function test_a_change_made_while_a_second_look_waits_does_not_wait_as_long(): void
    {
        $this->answer = static fn (): PolicyAssemblyDTO => self::policy(unreadable: ['forum']);
        $this->app->make(AppliedPolicyReviewInterface::class)->check();
        $this->assertSame(1, $this->waiting());

        ReviewAppliedPolicyJob::ask();
        $this->answer = static fn (): PolicyAssemblyDTO => self::policy(['forum' => 'Foro', 'surveys' => 'Encuestas'], ['forum']);
        $this->travel(1)->minutes();
        $this->work();

        $this->assertSame(['module_added surveys'], $this->told());
    }

    public function test_a_module_that_fails_while_another_waits_for_its_second_look_has_one_too(): void
    {
        $this->answer = static fn (): PolicyAssemblyDTO => self::policy(unreadable: ['forum']);
        $this->app->make(AppliedPolicyReviewInterface::class)->check();
        $this->travel(14)->minutes();
        $this->answer = static fn (): PolicyAssemblyDTO => self::policy(unreadable: ['forum', 'surveys']);
        // Seen by a check that is not the second look, a minute before it
        $this->app->make(AppliedPolicyReviewInterface::class)->check();
        $this->assertSame(['module_gap forum'], $this->told());

        $this->travel(1)->minutes();
        $this->work();
        $this->assertSame(['module_gap forum'], $this->told());
        $this->assertSame(1, $this->waiting(), 'Another one, for the module that failed later');

        $this->travel(15)->minutes();
        $this->work();
        $this->assertSame(['module_gap forum', 'module_gap surveys'], $this->told());
        $this->assertSame(0, $this->waiting(), 'And nothing goes on forever');
    }

    public function test_a_policy_that_cannot_be_put_together_is_tried_three_times_and_leaves_nothing_behind(): void
    {
        $tries = 0;
        $this->answer = static function () use (&$tries): null {
            $tries++;

            return null;
        };
        ReviewAppliedPolicyJob::ask();

        for ($i = 0; $i < 5; $i++) {
            $this->travel(2)->minutes();
            $this->work();
        }

        $this->assertSame(3, $tries);
        $this->assertSame(0, $this->waiting());
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertSame([], $this->told());
    }

    public function test_with_a_queue_that_does_not_wait_a_second_look_asks_for_no_other(): void
    {
        config(['queue.default' => 'sync']);
        $this->answer = static fn (): PolicyAssemblyDTO => self::policy(unreadable: ['forum']);

        $this->app->make(AppliedPolicyReviewInterface::class)->check();

        $this->assertSame([], $this->told());
    }
}
