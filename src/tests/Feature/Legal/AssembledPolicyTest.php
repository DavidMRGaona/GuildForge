<?php

declare(strict_types=1);

namespace Tests\Feature\Legal;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Legal\DTOs\PolicyApplicationDTO;
use App\Application\Legal\DTOs\PolicyAssemblyAnswerDTO;
use App\Application\Legal\DTOs\PolicyAssemblyDTO;
use App\Application\Legal\DTOs\PolicyGapDTO;
use App\Application\Legal\DTOs\PolicyModuleTextDTO;
use App\Application\Legal\DTOs\PrivacyPolicyStateDTO;
use App\Application\Legal\Services\AssembledPolicyInterface;
use App\Application\Legal\Services\LegalPageVersionsInterface;
use App\Application\Legal\Services\LegalTextStoreInterface;
use App\Application\Legal\Services\PolicyAssemblyRunnerInterface;
use App\Application\Legal\Services\SharedPolicyAssemblyInterface;
use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Legal\Enums\PolicyGapReason;
use App\Domain\Legal\Enums\PolicyNotAppliedReason;
use App\Domain\Legal\Enums\PolicyTextOrigin;
use App\Domain\Legal\Exceptions\LegalHistoryNotWritableException;
use App\Domain\Legal\Exceptions\LegalTextChangedMeanwhileException;
use App\Domain\Legal\Exceptions\LegalTextNotReadableException;
use App\Infrastructure\Legal\Policy\AppliedPolicyRecord;
use App\Infrastructure\Legal\Policy\PolicyAssemblyOutput;
use App\Infrastructure\Legal\PrivacyPolicyKeys;
use App\Infrastructure\Persistence\Eloquent\Models\LegalPageVersionModel;
use App\Infrastructure\Search\Jobs\RefreshSearchDocumentJob;
use Closure;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Legal\InProcessPolicyAssemblyRunner;
use Tests\TestCase;

/**
 * Applying the policy put together from the modules (core#1286).
 */
final class AssembledPolicyTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string ACTOR = '0197a000-0000-7000-8000-000000000001';

    private function settings(): SettingsServiceInterface
    {
        return $this->app->make(SettingsServiceInterface::class);
    }

    /**
     * @param  list<PolicyGapDTO>  $gaps
     */
    private static function assembly(string $html = '<p>Montada</p>', array $gaps = [], bool $modulesRead = true): PolicyAssemblyDTO
    {
        return new PolicyAssemblyDTO($html, $gaps, [], ['forum'], $modulesRead, moduleTexts: [new PolicyModuleTextDTO('forum', PolicyTextOrigin::Own, '2.0.0', 'huella')]);
    }

    private function answering(?PolicyAssemblyDTO $assembly): void
    {
        $this->app->instance(PolicyAssemblyRunnerInterface::class, new InProcessPolicyAssemblyRunner(static fn (): ?PolicyAssemblyDTO => $assembly));
        // Another one than the last answer, which would do for a few seconds
        Cache::forget('legal_policy_assembly:last');
    }

    private function state(): string
    {
        return $this->app->make(LegalTextStoreInterface::class)->privacyPolicy()->fingerprint();
    }

    private function apply(PolicyAssemblyDTO $seen, bool $accepted = false, ?string $state = null): PolicyApplicationDTO
    {
        return $this->app->make(AssembledPolicyInterface::class)->apply($seen->fingerprint(), $state ?? $this->state(), $accepted, self::ACTOR);
    }

    /**
     * @param  Closure(): PolicyApplicationDTO  $applying
     */
    private function assertRefused(PolicyNotAppliedReason $reason, Closure $applying): void
    {
        $before = $this->state();

        $this->assertSame($reason, $applying()->reason);

        $this->assertSame($before, $this->state(), 'Nothing was saved');
        $this->assertSame(0, LegalPageVersionModel::query()->count());
    }

    public function test_it_becomes_what_the_page_shows_and_the_own_text_is_kept(): void
    {
        $this->settings()->set(PrivacyPolicyKeys::OWN_TEXT, '<p>Mi texto</p>');
        $this->settings()->set(PrivacyPolicyKeys::ADDENDUM, '<p>Apartado</p>');
        $this->settings()->set(PrivacyPolicyKeys::PUBLISHED, '1');
        $this->answering(self::assembly());
        Queue::fake([RefreshSearchDocumentJob::class]);

        $this->apply(self::assembly());

        $policy = $this->app->make(LegalTextStoreInterface::class)->privacyPolicy();
        $this->assertSame("<p>Montada</p>\n\n<p>Apartado</p>", $policy->inForce()->content);
        $this->assertTrue($policy->inForce()->published);
        $this->assertSame('<p>Mi texto</p>', $policy->ownText);
        Queue::assertPushedTimes(RefreshSearchDocumentJob::class, 1);

        // The text there was, kept as own and with nobody's name, then the applied one with who did it
        $this->assertSame(
            [['before_history', 'own', '<p>Mi texto</p>', null], ['applied', 'assembled', "<p>Montada</p>\n\n<p>Apartado</p>", self::ACTOR]],
            LegalPageVersionModel::query()->orderBy('created_at')->orderBy('id')->get()->map(static fn (LegalPageVersionModel $row): array => [$row->reason, $row->kind, $row->content, $row->changed_by])->all(),
        );
    }

    public function test_it_keeps_what_the_policy_was_made_of_without_any_text(): void
    {
        $gap = new PolicyGapDTO('dice', PolicyGapReason::NoText, false);
        $this->answering(self::assembly(gaps: [$gap]));

        $this->apply(self::assembly(gaps: [$gap]), accepted: true);

        $record = json_decode((string) $this->settings()->getStored(PrivacyPolicyKeys::APPLIED_RECORD), true);
        $this->assertIsArray($record);
        $this->assertSame([['module' => 'forum', 'origin' => 'own', 'version' => '2.0.0', 'fingerprint' => 'huella']], $record['texts']);
        $this->assertSame('dice', $record['gaps'][0]['module']);
        $this->assertArrayHasKey('applied_at', $record);
        $this->assertStringNotContainsString('Montada', (string) json_encode($record));
    }

    public function test_it_is_not_applied_when_it_cannot_be_put_together(): void
    {
        $this->answering(null);

        $this->assertRefused(PolicyNotAppliedReason::NotAssembled, fn () => $this->apply(self::assembly()));
    }

    public function test_it_is_never_applied_when_the_modules_cannot_be_read_even_if_somebody_accepts(): void
    {
        $this->answering(self::assembly(modulesRead: false));

        $this->assertRefused(PolicyNotAppliedReason::ModulesUnread, fn () => $this->apply(self::assembly(modulesRead: false), accepted: true));
    }

    public function test_it_is_not_applied_when_it_is_not_what_the_person_was_looking_at(): void
    {
        $this->answering(self::assembly('<p>Otra cosa</p>'));

        $this->assertRefused(PolicyNotAppliedReason::Changed, fn () => $this->apply(self::assembly()));
    }

    public function test_what_is_missing_has_to_be_accepted(): void
    {
        $gaps = [new PolicyGapDTO('forum', PolicyGapReason::Unreadable, true)];
        $this->answering(self::assembly(gaps: $gaps));

        $this->assertRefused(PolicyNotAppliedReason::GapsNotAccepted, fn () => $this->apply(self::assembly(gaps: $gaps)));
        // A gap that appeared since is another policy: accepting the earlier one is not enough
        $this->assertRefused(PolicyNotAppliedReason::Changed, fn () => $this->apply(self::assembly(), accepted: true));

        $this->apply(self::assembly(gaps: $gaps), accepted: true);
        $this->assertSame('<p>Montada</p>', $this->settings()->getStored(PrivacyPolicyKeys::APPLIED_TEXT));
    }

    public function test_it_never_undoes_what_somebody_saved_meanwhile(): void
    {
        $opened = $this->state();
        $this->settings()->set(PrivacyPolicyKeys::ADDENDUM, '<p>De otra persona</p>');
        $this->answering(self::assembly());

        try {
            $this->apply(self::assembly(), state: $opened);
            $this->fail('It was applied');
        } catch (LegalTextChangedMeanwhileException) {
            $this->assertNull($this->settings()->getStored(PrivacyPolicyKeys::APPLIED_TEXT));
        }
    }

    public function test_without_its_version_in_the_history_nothing_is_saved(): void
    {
        $versions = Mockery::mock(LegalPageVersionsInterface::class);
        $versions->shouldReceive('recordChange')->once()->andThrow(LegalHistoryNotWritableException::unavailable());
        $this->app->instance(LegalPageVersionsInterface::class, $versions);
        $this->answering(self::assembly());
        $before = $this->state();

        try {
            $this->apply(self::assembly());
            $this->fail('It was applied');
        } catch (LegalHistoryNotWritableException) {
            $this->assertSame($before, $this->state());
        }
    }

    public function test_a_text_with_a_period_that_cannot_be_read_is_not_applied(): void
    {
        $this->answering(self::assembly('<p>{{plazo_baja}}</p>'));
        $broken = Mockery::mock(RetentionPolicyInterface::class);
        $broken->shouldReceive('deletionGrace')->andThrow(new RuntimeException('down'));
        $this->app->instance(RetentionPolicyInterface::class, $broken);

        try {
            $this->apply(self::assembly('<p>{{plazo_baja}}</p>'));
            $this->fail('It was applied');
        } catch (LegalTextNotReadableException $exception) {
            $this->assertSame([PrivacyPolicyKeys::SLUG], $exception->pages);
            $this->assertNull($this->settings()->getStored(PrivacyPolicyKeys::APPLIED_TEXT));
        }
    }

    public function test_it_is_refused_while_impersonating_before_asking_any_module(): void
    {
        $context = Mockery::mock(ImpersonationContextInterface::class);
        $context->shouldReceive('isActive')->andReturn(true);
        $this->app->instance(ImpersonationContextInterface::class, $context);
        $runner = new InProcessPolicyAssemblyRunner(static fn (): PolicyAssemblyDTO => self::assembly());
        $this->app->instance(PolicyAssemblyRunnerInterface::class, $runner);

        try {
            $this->apply(self::assembly());
            $this->fail('It was applied');
        } catch (LegalHistoryNotWritableException $exception) {
            $this->assertTrue($exception->isImpersonation());
            $this->assertSame(0, $runner->runs);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unreadableAnswers(): array
    {
        return [
            'nothing' => [''],
            'only what a module prints' => ["hola\nprivacy-policy"],
            'cut short' => ['privacy-policy-assembly:{"html":"<p>Mont'],
            'a reason nobody knows' => ['privacy-policy-assembly:{"html":"<p>a</p>","gaps":[{"module":"forum","reason":"x","reserve":false,"kept":false}],"reserves":[],"own":[],"kept":{},"modules_read":true,"measurement_read":true,"language":"es","texts":[]}'],
            'no text' => ['privacy-policy-assembly:{"html":" ","gaps":[],"reserves":[],"own":[],"kept":{},"modules_read":true,"measurement_read":true,"language":"es","texts":[]}'],
            'no gaps said' => ['privacy-policy-assembly:{"html":"<p>a</p>","reserves":[],"own":[],"kept":{},"modules_read":true,"measurement_read":true,"language":"es","texts":[]}'],
        ];
    }

    #[DataProvider('unreadableAnswers')]
    public function test_an_answer_that_does_not_fit_is_no_policy(string $output): void
    {
        $this->assertNull(PolicyAssemblyOutput::fromOutput($output));
    }

    public function test_while_somebody_else_puts_it_together_for_too_long_it_says_so(): void
    {
        $busy = Mockery::mock(SharedPolicyAssemblyInterface::class);
        $busy->shouldReceive('get')->once()->withArgs(static fn (bool $again = false, int $waitSeconds = 0): bool => ! $again && $waitSeconds > 0 && $waitSeconds <= 10)->andReturn(PolicyAssemblyAnswerDTO::busy());
        $this->app->instance(SharedPolicyAssemblyInterface::class, $busy);

        $this->assertRefused(PolicyNotAppliedReason::Busy, fn () => $this->apply(self::assembly()));
    }

    public function test_the_texts_are_read_and_locked_before_writing(): void
    {
        $this->answering(self::assembly());
        $real = $this->app->make(LegalTextStoreInterface::class);
        $state = $this->state();
        $calls = [];
        $store = Mockery::mock(LegalTextStoreInterface::class);
        $store->shouldReceive('readForSave')->once()->andReturnUsing(function () use ($real, &$calls): array {
            $calls[] = ['locks', DB::transactionLevel() > 1];

            return $real->readForSave();
        });
        $store->shouldReceive('privacyPolicy')->andReturnUsing(function () use ($real, &$calls): PrivacyPolicyStateDTO {
            $calls[] = ['reads', DB::transactionLevel() > 1];

            return $real->privacyPolicy();
        });
        $this->app->instance(LegalTextStoreInterface::class, $store);

        $this->apply(self::assembly(), state: $state);

        // Read before the lock, a save made at that moment would be undone
        $this->assertSame([['locks', true], ['reads', true]], array_slice($calls, 0, 2));
    }

    public function test_the_version_before_says_whose_text_it_was(): void
    {
        // An assembled one applied before there was a history
        $this->settings()->set(PrivacyPolicyKeys::MODE, 'assembled');
        $this->settings()->set(PrivacyPolicyKeys::APPLIED_TEXT, '<p>Montada antigua</p>');
        $this->answering(self::assembly());

        $this->apply(self::assembly());

        $this->assertSame([['before_history', 'assembled'], ['applied', 'assembled']], LegalPageVersionModel::query()->orderBy('created_at')->orderBy('id')->get()->map(static fn (LegalPageVersionModel $row): array => [$row->reason, $row->kind])->all());
    }

    public function test_what_was_missing_is_noted_and_a_record_that_cannot_be_read_is_not_a_whole_policy(): void
    {
        $record = AppliedPolicyRecord::encode(new PolicyAssemblyDTO('<p>a</p>', [new PolicyGapDTO('dice', PolicyGapReason::NoText, false)], [], [], measurementRead: false), now());

        $missing = AppliedPolicyRecord::missing($record);
        $this->assertSame('dice', $missing['gaps'][0]->module ?? null);
        $this->assertFalse($missing['measurementRead'] ?? null);

        foreach ([null, '', '{}', '{"measurement_read":true}', '{"measurement_read":true,"gaps":[{"module":"x","reason":"y"}]}'] as $broken) {
            $this->assertNull(AppliedPolicyRecord::missing($broken));
        }
    }
}
