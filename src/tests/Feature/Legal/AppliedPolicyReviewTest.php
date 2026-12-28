<?php

declare(strict_types=1);

namespace Tests\Feature\Legal;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Legal\DTOs\PolicyAssemblyDTO;
use App\Application\Legal\DTOs\PolicyChangeDTO;
use App\Application\Legal\DTOs\PolicyGapDTO;
use App\Application\Legal\DTOs\PolicyListItemDTO;
use App\Application\Legal\DTOs\PolicyModuleTextDTO;
use App\Application\Legal\DTOs\PolicyPiecesDTO;
use App\Application\Legal\DTOs\UsageMeasurementDTO;
use App\Application\Legal\Services\AppliedPolicyReviewInterface;
use App\Application\Legal\Services\AssembledPolicyInterface;
use App\Application\Legal\Services\LegalTextStoreInterface;
use App\Application\Legal\Services\PolicyAssemblyRunnerInterface;
use App\Application\Legal\Services\PrivacyPolicyAssemblerInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Legal\Enums\PolicyGapReason;
use App\Domain\Legal\Enums\PolicyListSlot;
use App\Domain\Legal\Enums\PolicyReviewOutcome;
use App\Domain\Legal\Enums\PolicyTextOrigin;
use App\Domain\Legal\Exceptions\LegalHistoryNotWritableException;
use App\Domain\Modules\Events\ModuleDisabled;
use App\Domain\Modules\Events\ModuleEnabled;
use App\Infrastructure\Legal\Jobs\ReviewAppliedPolicyJob;
use App\Infrastructure\Legal\Policy\PolicyCoreTexts;
use App\Infrastructure\Legal\Policy\PolicyPiecesFingerprint;
use App\Infrastructure\Legal\Policy\PolicyWriter;
use App\Infrastructure\Legal\PrivacyPolicyKeys;
use Closure;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Legal\InProcessPolicyAssemblyRunner;
use Tests\TestCase;

/**
 * Finding out that the applied privacy policy no longer fits the site, and keeping it all the same (core#1287).
 */
final class AppliedPolicyReviewTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string ACTOR = '0197a000-0000-7000-8000-000000000001';

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->freezeSecond();
    }

    private function review(): AppliedPolicyReviewInterface
    {
        return $this->app->make(AppliedPolicyReviewInterface::class);
    }

    private function settings(): SettingsServiceInterface
    {
        return $this->app->make(SettingsServiceInterface::class);
    }

    /**
     * @param  array<string, string>  $modules  module => what it says
     * @param  list<PolicyGapDTO>  $gaps
     * @param  array<string, string>|null  $parts  the parts of the core's text, which are in the policy too
     */
    private static function policy(array $modules = ['forum' => 'Foro'], array $gaps = [], bool $modulesRead = true, string $core = 'Política', ?array $parts = null, UsageMeasurementDTO $usage = new UsageMeasurementDTO): PolicyAssemblyDTO
    {
        $texts = [];

        foreach ($modules as $module => $text) {
            $texts[] = new PolicyModuleTextDTO($module, PolicyTextOrigin::Own, '1.0.0', hash('sha256', $text));
        }

        return new PolicyAssemblyDTO("<p>{$core}</p><p>".implode('</p><p>', [...$modules, ...($parts ?? [])]).'</p>', $gaps, [], [], $modulesRead, moduleTexts: $texts, coreTexts: $parts ?? ['base' => 'a'], usage: $usage);
    }

    private function now(PolicyAssemblyDTO|Closure|null $assembly): void
    {
        $this->app->instance(PolicyAssemblyRunnerInterface::class, new InProcessPolicyAssemblyRunner($assembly instanceof Closure ? $assembly : static fn (): ?PolicyAssemblyDTO => $assembly));
        Cache::forget('legal_policy_assembly:last');
    }

    private function applied(PolicyAssemblyDTO $assembly): void
    {
        $this->now($assembly);
        $state = $this->app->make(LegalTextStoreInterface::class)->privacyPolicy()->fingerprint();
        $this->assertNull($this->app->make(AssembledPolicyInterface::class)->apply($assembly->fingerprint(), $state, true, self::ACTOR)->reason);
        Cache::forget('legal_policy_assembly:last');
    }

    /**
     * @return list<string>
     */
    private function told(): array
    {
        return array_map(static fn (PolicyChangeDTO $change): string => trim($change->kind->value.' '.$change->module), $this->review()->status()->changes);
    }

    public function test_a_module_that_comes_is_told_until_the_policy_is_applied_again(): void
    {
        $this->applied(self::policy());
        $this->assertFalse($this->review()->hasNotice());

        $new = self::policy(['forum' => 'Foro', 'surveys' => 'Encuestas']);
        $this->now($new);

        $this->assertSame(PolicyReviewOutcome::Done, $this->review()->check());
        $this->assertTrue($this->review()->hasNotice());
        $this->assertSame(['module_added surveys'], $this->told());

        $this->applied($new);

        $this->assertFalse($this->review()->hasNotice());
        $this->assertSame([], $this->told());
    }

    public function test_a_policy_applied_before_it_told_about_accepting_the_terms_is_told_of_it(): void
    {
        $sentence = ' Si al crear la cuenta le pedimos que acepte los términos y condiciones, guardamos también la fecha y la versión que aceptó, para poder demostrarlo. Se borran al anonimizar la cuenta.';
        $now = $this->app->make(PrivacyPolicyAssemblerInterface::class)->assemble();
        $base = PolicyCoreTexts::parts([], new UsageMeasurementDTO)['base'];
        $this->assertSame(1, substr_count($now->html, $sentence));
        $this->assertSame(1, substr_count($base, $sentence));
        $this->assertSame(hash('sha256', $base), $now->coreTexts['base'], 'What the record keeps comes from that text');

        // The real policy, as it was applied before core#1308
        $this->applied(new PolicyAssemblyDTO(
            str_replace($sentence, '', $now->html),
            $now->gaps,
            $now->reserveModules,
            $now->ownTextModules,
            keptTextModules: $now->keptTextModules,
            moduleTexts: $now->moduleTexts,
            coreTexts: [...$now->coreTexts, 'base' => hash('sha256', str_replace($sentence, '', $base))],
            usage: $now->usage,
        ));
        $this->assertFalse($this->review()->hasNotice());

        $this->now($now);

        $this->assertSame(PolicyReviewOutcome::Done, $this->review()->check());
        $this->assertTrue($this->review()->hasNotice());
        $this->assertSame(['site_text'], $this->told());
        $this->assertStringNotContainsString($sentence, $this->app->make(LegalTextStoreInterface::class)->privacyPolicy()->inForce()->content, 'The page changes only when somebody applies it');

        $this->applied($now);

        $this->assertFalse($this->review()->hasNotice());
    }

    public function test_the_page_goes_on_showing_what_was_applied(): void
    {
        $this->applied(self::policy());
        $before = $this->app->make(LegalTextStoreInterface::class)->privacyPolicy()->fingerprint();
        $this->now(self::policy(['forum' => 'Otra cosa']));

        $this->review()->check();

        $this->assertSame($before, $this->app->make(LegalTextStoreInterface::class)->privacyPolicy()->fingerprint());
    }

    public function test_a_policy_never_applied_or_an_own_text_has_no_notices_and_nothing_is_put_together(): void
    {
        $runner = new InProcessPolicyAssemblyRunner(static fn (): PolicyAssemblyDTO => self::policy(['forum' => 'Otra cosa']));
        $this->app->instance(PolicyAssemblyRunnerInterface::class, $runner);
        $this->assertSame(PolicyReviewOutcome::NotInUse, $this->review()->check());

        $this->applied(self::policy());
        $this->now(self::policy(['forum' => 'Otra cosa']));
        $this->review()->check();
        $this->settings()->set(PrivacyPolicyKeys::MODE, 'own');
        $this->app->instance(PolicyAssemblyRunnerInterface::class, $runner);

        $this->assertSame(PolicyReviewOutcome::NotInUse, $this->review()->check());
        $this->assertFalse($this->review()->hasNotice());
        $this->assertSame(0, $runner->runs);
    }

    public function test_a_check_that_fails_leaves_what_was_known(): void
    {
        $this->applied(self::policy());
        $this->now(self::policy(['forum' => 'Otra cosa']));
        $this->review()->check();

        foreach ([null, self::policy([], modulesRead: false)] as $failed) {
            $this->now($failed);
            $this->assertSame(PolicyReviewOutcome::Unknown, $this->review()->check());
            $this->assertSame(['module_changed forum'], $this->told());
        }
    }

    public function test_a_module_that_cannot_be_read_is_told_only_when_it_is_still_so_later(): void
    {
        $this->applied(self::policy());
        $this->now(self::policy(gaps: [new PolicyGapDTO('forum', PolicyGapReason::Unreadable, false)]));

        $this->review()->check();
        $this->assertFalse($this->review()->hasNotice());
        Queue::assertPushed(ReviewAppliedPolicyJob::class, static fn (ReviewAppliedPolicyJob $job): bool => $job->delay === ReviewAppliedPolicyJob::SECOND_LOOK_SECONDS);

        // Looking again at once, as opening the page does, is no second look
        $this->travel(1)->minutes();
        $this->review()->check();
        $this->assertFalse($this->review()->hasNotice());
        Queue::assertPushedTimes(ReviewAppliedPolicyJob::class, 1);

        $this->travel(15)->minutes();
        $this->review()->check();
        $this->assertSame(['module_gap forum'], $this->told());
        $this->assertTrue($this->review()->hasNotice());
    }

    public function test_nothing_of_a_module_whose_copy_cannot_be_read_is_told_at_once(): void
    {
        $this->applied(self::policy());
        $this->now(self::policy(gaps: [new PolicyGapDTO('cards', PolicyGapReason::NoText, false), new PolicyGapDTO('dice', PolicyGapReason::KeptTextUnreadable, false), new PolicyGapDTO('dice', PolicyGapReason::NoText, false)]));

        $this->review()->check();
        $this->assertSame(['module_gap cards'], $this->told(), 'The one that says nothing with nothing failing is told');

        $this->travel(15)->minutes();
        $this->review()->check();
        $this->assertSame(['module_gap cards', 'module_gap dice', 'module_gap dice'], $this->told());
    }

    public function test_without_a_whole_record_a_failure_that_may_pass_concludes_nothing(): void
    {
        $this->applied(self::policy());
        $this->settings()->set(PrivacyPolicyKeys::APPLIED_RECORD, '');
        $this->now(self::policy(['forum' => 'Texto general'], [new PolicyGapDTO('forum', PolicyGapReason::Unreadable, true)]));

        $this->review()->check();
        $this->assertSame([], $this->told());

        $this->travel(15)->minutes();
        $this->review()->check();
        $this->assertSame(['module_gap forum', 'unrecorded'], $this->told());
    }

    public function test_a_module_that_could_be_read_again_is_never_told(): void
    {
        $gap = self::policy(gaps: [new PolicyGapDTO('forum', PolicyGapReason::NotLoaded, false)]);
        $this->applied(self::policy());
        $this->now($gap);
        $this->review()->check();

        $this->travel(15)->minutes();
        $this->now(self::policy());
        $this->review()->check();
        $this->travel(1)->days();
        $this->now($gap);
        $this->review()->check();

        $this->assertFalse($this->review()->hasNotice(), 'Another day it starts to count again');
    }

    public function test_what_was_told_of_a_module_stays_while_it_cannot_be_read(): void
    {
        $this->applied(self::policy());
        $this->now(self::policy(['forum' => 'Otra cosa']));
        $this->review()->check();
        $this->now(self::policy(['forum' => 'Otra cosa'], [new PolicyGapDTO('forum', PolicyGapReason::Unreadable, false)]));

        $this->review()->check();

        $this->assertSame(['module_changed forum'], $this->told());
    }

    public function test_keeping_the_applied_one_holds_for_what_there_was_and_not_for_what_comes_later(): void
    {
        $this->applied(self::policy());
        $this->now(self::policy(['forum' => 'Foro', 'surveys' => 'Encuestas']));
        $this->review()->check();

        $this->assertTrue($this->review()->keep($this->review()->status()->fingerprint(), self::ACTOR));
        $this->assertFalse($this->review()->hasNotice());
        $this->assertNotNull($this->review()->status()->keptAt);
        $this->assertSame(['module_added surveys'], $this->told(), 'It still says what the policy does not');

        $this->review()->check();
        $this->assertFalse($this->review()->hasNotice());

        $this->now(self::policy(['contacts' => 'Contactos', 'forum' => 'Foro', 'surveys' => 'Encuestas']));
        $this->review()->check();
        $this->assertTrue($this->review()->hasNotice());

        // The change kept, said in other words, is another one
        $this->review()->keep($this->review()->status()->fingerprint(), self::ACTOR);
        $this->now(self::policy(['contacts' => 'Contactos', 'forum' => 'Foro', 'surveys' => 'Encuestas nuevas']));
        $this->review()->check();
        $this->assertTrue($this->review()->hasNotice());
    }

    public function test_less_than_what_was_kept_is_not_told_again(): void
    {
        $this->applied(self::policy());
        $this->now(self::policy(['contacts' => 'Contactos', 'forum' => 'Foro', 'surveys' => 'Encuestas']));
        $this->review()->check();
        $this->review()->keep($this->review()->status()->fingerprint(), self::ACTOR);

        $this->now(self::policy(['forum' => 'Foro', 'surveys' => 'Encuestas']));
        $this->review()->check();

        $this->assertFalse($this->review()->hasNotice());
    }

    /**
     * With the real writer: the order and the way phrases are joined are the core's, and belong to no part of its text.
     */
    public function test_a_change_of_the_core_outside_its_parts_is_told_with_something_else_kept(): void
    {
        /** @param list<string> $names */
        $written = static function (array $names, bool $reworded = false): PolicyAssemblyDTO {
            $pieces = array_values(array_map(static fn (string $name): PolicyPiecesDTO => new PolicyPiecesDTO($name, listItems: [new PolicyListItemDTO(PolicyListSlot::Written, 'cosas de '.$name)]), $names));
            $html = (new PolicyWriter($pieces))->write();

            return new PolicyAssemblyDTO(
                $reworded ? str_replace('cosas de alfa', 'también cosas de alfa', $html) : $html,
                [], [], [],
                moduleTexts: array_map(static fn (PolicyPiecesDTO $one): PolicyModuleTextDTO => new PolicyModuleTextDTO($one->module, PolicyTextOrigin::Own, '1.0.0', PolicyPiecesFingerprint::of($one)), $pieces),
                coreTexts: PolicyCoreTexts::fingerprints($pieces, new UsageMeasurementDTO),
            );
        };
        $this->applied($written(['alfa']));
        $this->now($written(['alfa', 'beta', 'gamma']));
        $this->review()->check();
        $this->review()->keep($this->review()->status()->fingerprint(), self::ACTOR);
        $this->review()->check();
        $this->assertFalse($this->review()->hasNotice());

        $this->now($written(['alfa', 'beta', 'gamma'], reworded: true));
        $this->review()->check();
        $this->assertTrue($this->review()->hasNotice());
        $this->assertSame(['module_added beta', 'module_added gamma', 'site_text'], $this->told());

        // One of the modules goes before anybody looks: the other change is still there to be told
        $this->now($written(['alfa', 'beta'], reworded: true));
        $this->review()->check();
        $this->assertSame(['module_added beta', 'site_text'], $this->told());
        $this->assertTrue($this->review()->hasNotice());

        $this->review()->keep($this->review()->status()->fingerprint(), self::ACTOR);
        $this->review()->check();
        $this->assertFalse($this->review()->hasNotice());
    }

    public function test_what_was_kept_follows_the_site_when_there_is_less_of_it(): void
    {
        $this->applied(self::policy());
        $this->now(self::policy(['contacts' => 'Contactos', 'forum' => 'Foro', 'surveys' => 'Encuestas']));
        $this->review()->check();
        $this->review()->keep($this->review()->status()->fingerprint(), self::ACTOR);
        $this->now(self::policy(['forum' => 'Foro', 'surveys' => 'Encuestas']));
        $this->review()->check();
        $this->assertFalse($this->review()->hasNotice());

        $this->now(self::policy(['forum' => 'Foro', 'surveys' => 'Encuestas'], core: 'Política con otras palabras'));
        $this->review()->check();

        $this->assertTrue($this->review()->hasNotice());
        $this->assertSame(['module_added surveys', 'site_text'], $this->told());
    }

    /**
     * @return iterable<string, array{Closure(string, string): PolicyAssemblyDTO, string}>
     */
    public static function partsTheAppliedOneHadNot(): iterable
    {
        yield 'what the core announces, with the module that announces' => [
            static fn (string $part, string $base): PolicyAssemblyDTO => self::policy(['channel-notifications' => 'Canales', 'forum' => 'Foro'], parts: ['base' => $base, 'announced_gap' => $part]),
            'module_added channel-notifications',
        ];
        yield 'the statistics, with the measurement' => [
            static fn (string $part, string $base): PolicyAssemblyDTO => self::policy(parts: ['base' => $base, 'statistics' => $part], usage: new UsageMeasurementDTO(measured: true)),
            'statistics_added',
        ];
    }

    /**
     * @param  Closure(string, string): PolicyAssemblyDTO  $with
     */
    #[DataProvider('partsTheAppliedOneHadNot')]
    public function test_a_change_of_a_part_of_the_core_that_came_with_what_was_kept_is_told(Closure $with, string $kept): void
    {
        $this->applied(self::policy(parts: ['base' => 'base uno']));
        $this->now($with('parte uno', 'base uno'));
        $this->review()->check();
        $this->review()->keep($this->review()->status()->fingerprint(), self::ACTOR);
        $this->review()->check();
        $this->assertSame([$kept], $this->told());
        $this->assertFalse($this->review()->hasNotice());

        $this->now($with('parte dos', 'base uno'));
        $this->review()->check();
        $this->assertSame([$kept, 'site_text'], $this->told());
        $this->assertTrue($this->review()->hasNotice());
        $this->review()->check();
        $this->assertTrue($this->review()->hasNotice(), 'It is still so');

        $this->review()->keep($this->review()->status()->fingerprint(), self::ACTOR);
        $this->review()->check();
        $this->assertFalse($this->review()->hasNotice());

        // Also when another change of the core's text is in the list, already put aside
        $this->now($with('parte dos', 'base dos'));
        $this->review()->check();
        $this->review()->keep($this->review()->status()->fingerprint(), self::ACTOR);
        $this->now($with('parte tres', 'base dos'));
        $this->review()->check();
        $this->assertTrue($this->review()->hasNotice());
    }

    public function test_the_text_of_the_site_that_changes_twice_before_anybody_looks_is_put_aside_at_once(): void
    {
        $policy = static fn (string $base): PolicyAssemblyDTO => self::policy(['forum' => 'Foro', 'surveys' => 'Encuestas'], parts: ['base' => $base]);
        $this->applied(self::policy(parts: ['base' => 'uno']));
        $this->now($policy('uno'));
        $this->review()->check();
        $this->review()->keep($this->review()->status()->fingerprint(), self::ACTOR);

        foreach (['dos', 'tres'] as $base) {
            $this->now($policy($base));
            $this->review()->check();
            $this->assertSame(['module_added surveys', 'site_text'], $this->told());
            $this->assertTrue($this->review()->hasNotice());
        }

        $this->review()->keep($this->review()->status()->fingerprint(), self::ACTOR);
        $this->review()->check();

        $this->assertFalse($this->review()->hasNotice());
    }

    public function test_only_what_the_person_saw_is_kept(): void
    {
        $this->applied(self::policy());
        $this->now(self::policy(['forum' => 'Foro', 'surveys' => 'Encuestas']));
        $this->review()->check();
        $seen = $this->review()->status()->fingerprint();
        $this->now(self::policy(['contacts' => 'Contactos', 'forum' => 'Foro', 'surveys' => 'Encuestas']));
        $this->review()->check();

        $this->assertFalse($this->review()->keep($seen, self::ACTOR));
        $this->assertTrue($this->review()->hasNotice());
    }

    public function test_nothing_is_kept_while_impersonating(): void
    {
        $this->applied(self::policy());
        $this->now(self::policy(['forum' => 'Otra cosa']));
        $this->review()->check();
        $context = Mockery::mock(ImpersonationContextInterface::class);
        $context->shouldReceive('isActive')->andReturnTrue();
        $this->app->instance(ImpersonationContextInterface::class, $context);

        try {
            $this->review()->keep($this->review()->status()->fingerprint(), self::ACTOR);
            $this->fail('It should have been refused');
        } catch (LegalHistoryNotWritableException) {
            $this->assertTrue($this->review()->hasNotice());
        }
    }

    public function test_a_check_that_began_before_applying_or_going_to_the_own_text_is_thrown_away(): void
    {
        $this->applied(self::policy());
        $new = self::policy(['forum' => 'Foro', 'surveys' => 'Encuestas']);

        // While the old policy is being put together, somebody applies the new one
        $this->now(function () use ($new): PolicyAssemblyDTO {
            DB::table('settings')->where('key', PrivacyPolicyKeys::APPLIED_TEXT)->update(['value' => $new->html]);

            return self::policy();
        });
        $this->assertSame(PolicyReviewOutcome::Outdated, $this->review()->check());
        $this->assertSame([], $this->told());

        $this->now(function (): PolicyAssemblyDTO {
            DB::table('settings')->where('key', PrivacyPolicyKeys::MODE)->update(['value' => 'own']);

            return self::policy(['forum' => 'Otra cosa']);
        });
        $this->assertSame(PolicyReviewOutcome::Outdated, $this->review()->check());
        $this->assertNull($this->settings()->getStored(PrivacyPolicyKeys::REVIEW) === '' ? null : json_decode((string) $this->settings()->getStored(PrivacyPolicyKeys::REVIEW), true)['changes'][0] ?? null);
    }

    public function test_applying_the_same_text_again_also_throws_away_a_check_on_its_way(): void
    {
        $this->applied(self::policy());
        $before = $this->review()->applied();
        $this->assertNotNull($before);

        $this->travel(1)->seconds();
        $this->applied(self::policy());

        $this->assertSame(PolicyReviewOutcome::Outdated, $this->review()->note($before, self::policy(['forum' => 'Otra cosa'])));
        $this->assertSame([], $this->told());
    }

    public function test_a_stored_result_that_cannot_be_read_is_no_notice(): void
    {
        $this->applied(self::policy());

        foreach (['{', '[]', '{"changes":[{"kind":"other"}]}'] as $stored) {
            $this->settings()->set(PrivacyPolicyKeys::REVIEW, $stored);
            $this->assertFalse($this->review()->hasNotice());
            $this->assertSame([], $this->told());
        }
    }

    public function test_a_change_of_a_module_or_of_the_measurement_asks_for_one_check_a_minute_later(): void
    {
        event(new ModuleEnabled('id', 'forum'));
        Queue::assertNotPushed(ReviewAppliedPolicyJob::class);

        $this->applied(self::policy());
        event(new ModuleEnabled('id', 'forum'));
        event(new ModuleDisabled('id', 'surveys'));
        $this->settings()->set('analytics_enabled', '1');

        Queue::assertPushedTimes(ReviewAppliedPolicyJob::class, 1);
        Queue::assertPushed(ReviewAppliedPolicyJob::class, static fn (ReviewAppliedPolicyJob $job): bool => $job->delay === ReviewAppliedPolicyJob::AFTER_A_CHANGE_SECONDS);
    }

    public function test_a_change_inside_a_transaction_asks_once_it_is_committed_and_never_when_it_is_undone(): void
    {
        $this->applied(self::policy());

        try {
            DB::transaction(static function (): never {
                event(new ModuleEnabled('id', 'forum'));

                throw new RuntimeException('undone');
            });
        } catch (RuntimeException) {
            Queue::assertNotPushed(ReviewAppliedPolicyJob::class);
        }

        DB::transaction(static function (): void {
            event(new ModuleEnabled('id', 'forum'));
            Queue::assertNotPushed(ReviewAppliedPolicyJob::class);
        });

        Queue::assertPushedTimes(ReviewAppliedPolicyJob::class, 1);
    }

    public function test_the_job_looks_at_what_there_is_when_it_runs(): void
    {
        $this->applied(self::policy());
        $job = new ReviewAppliedPolicyJob;
        $this->now(self::policy(['forum' => 'Foro', 'surveys' => 'Encuestas']));

        $job->handle($this->review());

        $this->assertSame(['module_added surveys'], $this->told());
    }

    public function test_the_daily_command_checks_it_and_fails_when_it_cannot(): void
    {
        $this->assertSame(0, Artisan::call('privacy-policy:review'));
        $this->applied(self::policy());
        $this->now(self::policy(['forum' => 'Otra cosa']));
        $this->assertSame(0, Artisan::call('privacy-policy:review'));
        $this->assertSame(['module_changed forum'], $this->told());

        $this->now(null);
        $this->assertSame(1, Artisan::call('privacy-policy:review'));
    }
}
