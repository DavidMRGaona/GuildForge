<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Policy;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Legal\DTOs\PolicyAssemblyDTO;
use App\Application\Legal\DTOs\PolicyChangeDTO;
use App\Application\Legal\DTOs\PolicyReviewDTO;
use App\Application\Legal\Services\AppliedPolicyReviewInterface;
use App\Application\Legal\Services\LegalTextStoreInterface;
use App\Application\Legal\Services\SharedPolicyAssemblyInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Legal\Enums\PolicyReviewOutcome;
use App\Domain\Legal\Enums\PrivacyPolicyMode;
use App\Domain\Legal\Exceptions\LegalHistoryNotWritableException;
use App\Infrastructure\Legal\Jobs\ReviewAppliedPolicyJob;
use App\Infrastructure\Legal\PrivacyPolicyKeys;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * See AppliedPolicyReviewInterface. Two settings: what the last check found (AppliedPolicyReviewNotes) and what was put
 * aside (KeptAppliedPolicy). Applying empties both (AssembledPolicy).
 */
final readonly class AppliedPolicyReview implements AppliedPolicyReviewInterface
{
    /** A module that cannot be read counts when it was already so this long ago. Less than the wait of the second look */
    private const int MAY_PASS_SECONDS = 600;

    /** The process takes 30 seconds at most, and a job has 60 */
    private const int WAIT_SECONDS = 10;

    /** With nothing new, the moment of the last check is not written again before this: each write renews the settings cache */
    private const int NOTE_AGAIN_SECONDS = 60;

    public function __construct(
        private SharedPolicyAssemblyInterface $assemblies,
        private LegalTextStoreInterface $store,
        private SettingsServiceInterface $settings,
        private ImpersonationContextInterface $impersonation,
        private Cache $cache,
    ) {}

    public function check(): PolicyReviewOutcome
    {
        $applied = $this->applied();

        if ($applied === null) {
            return PolicyReviewOutcome::NotInUse;
        }

        $assembly = $this->assemblies->get(again: true, waitSeconds: self::WAIT_SECONDS)->assembly;
        $outcome = $assembly instanceof PolicyAssemblyDTO ? $this->note($applied, $assembly) : PolicyReviewOutcome::Unknown;

        if ($outcome === PolicyReviewOutcome::Unknown) {
            (new DailyWarnings('policy_review:warned:', fn (): Cache => $this->cache))->warn(
                'unknown',
                'It could not be checked whether the applied privacy policy still fits the site, so what was known stays.',
                ['assembled' => $assembly instanceof PolicyAssemblyDTO],
            );
        }

        return $outcome;
    }

    public function applied(): ?string
    {
        $policy = $this->store->privacyPolicy();

        return $policy->usesAssembled() ? hash('sha256', $policy->appliedText."\n".$this->stored(PrivacyPolicyKeys::APPLIED_RECORD)) : null;
    }

    public function note(string $applied, PolicyAssemblyDTO $now): PolicyReviewOutcome
    {
        // What is written there is undone, and a check is nobody's action
        if ($this->impersonation->isActive()) {
            return PolicyReviewOutcome::Unknown;
        }

        $waiting = false;
        $outcome = DB::transaction(function () use ($applied, $now, &$waiting): PolicyReviewOutcome {
            // Applying and saving lock the same rows, so none of them happens between looking and noting
            $this->store->readForSave();

            if ($this->applied() !== $applied) {
                return PolicyReviewOutcome::Outdated;
            }

            $appliedText = $this->store->privacyPolicy()->appliedText;
            $found = AppliedPolicyComparison::changes($appliedText, $this->stored(PrivacyPolicyKeys::APPLIED_RECORD), $now);

            if ($found === null) {
                return PolicyReviewOutcome::Unknown;
            }

            $before = AppliedPolicyReviewNotes::read($this->stored(PrivacyPolicyKeys::REVIEW));
            $after = $before->after($found, now()->toDateTimeImmutable(), self::MAY_PASS_SECONDS, AppliedPolicyComparison::textFingerprint($now->html), AppliedPolicyComparison::composition($now), $now->coreTexts);

            if (! AppliedPolicyComparison::sameText($appliedText, $now->html)) {
                $after = $this->withWhatWasKept($before, $after);
            }

            $waiting = $after->waiting !== [];

            if (! $after->saysTheSameAs($before) || (int) $before->checkedAt?->getTimestamp() <= now()->getTimestamp() - self::NOTE_AGAIN_SECONDS) {
                $this->settings->set(PrivacyPolicyKeys::REVIEW, $after->encode());
            }

            return PolicyReviewOutcome::Done;
        });

        // While there is something to look at again, and not only when it is new: the one asked for before may have come too
        // soon for what failed after. Only one waits in the queue
        if ($waiting) {
            ReviewAppliedPolicyJob::ask(secondLook: true);
        }

        return $outcome;
    }

    /**
     * Looks at the policy that would come out next to the one there was when somebody kept the applied one.
     */
    private function withWhatWasKept(AppliedPolicyReviewNotes $before, AppliedPolicyReviewNotes $after): AppliedPolicyReviewNotes
    {
        $kept = KeptAppliedPolicy::read($this->stored(PrivacyPolicyKeys::REVIEW_KEPT));
        $siteText = $kept->siteTextSince($before, $after);

        if ($siteText instanceof PolicyChangeDTO) {
            return $after->withSiteText($siteText);
        }

        // Nothing is concluded from a policy that may be another in a moment
        if ($after->waiting === [] && $kept->covers($after) && ! $kept->isOf($after)) {
            $this->settings->set(PrivacyPolicyKeys::REVIEW_KEPT, $kept->following($after)->encode());
        }

        return $after;
    }

    public function status(): PolicyReviewDTO
    {
        $policy = $this->store->privacyPolicy();

        return $policy->usesAssembled()
            ? $this->describe($this->stored(PrivacyPolicyKeys::REVIEW), $this->stored(PrivacyPolicyKeys::REVIEW_KEPT), AppliedPolicyComparison::textFingerprint($policy->appliedText))
            : new PolicyReviewDTO;
    }

    public function hasNotice(): bool
    {
        // Every page of the panel asks, so the applied text is not read. Without one there is nothing noted
        return $this->settings->get(PrivacyPolicyKeys::MODE) === PrivacyPolicyMode::Assembled->value
            && $this->describe($this->settings->get(PrivacyPolicyKeys::REVIEW), $this->settings->get(PrivacyPolicyKeys::REVIEW_KEPT))->hasNotice();
    }

    public function keep(string $seen, ?string $actorId): bool
    {
        if ($this->impersonation->isActive()) {
            throw LegalHistoryNotWritableException::impersonating();
        }

        $kept = DB::transaction(function () use ($seen): int {
            $this->store->readForSave();
            $status = $this->status();

            if ($status->changes === [] || ! hash_equals($status->fingerprint(), $seen)) {
                return 0;
            }

            $kept = KeptAppliedPolicy::read($this->stored(PrivacyPolicyKeys::REVIEW_KEPT))
                ->with(AppliedPolicyReviewNotes::read($this->stored(PrivacyPolicyKeys::REVIEW)), now()->toDateTimeImmutable());
            $this->settings->set(PrivacyPolicyKeys::REVIEW_KEPT, $kept->encode());

            return count($status->changes);
        });

        if ($kept > 0) {
            Log::info('The applied privacy policy was kept over what the site does now', ['actor_id' => $actorId, 'changes' => $kept]);
        }

        return $kept > 0;
    }

    private function describe(mixed $review, mixed $kept, ?string $appliedText = null): PolicyReviewDTO
    {
        $notes = AppliedPolicyReviewNotes::read($review);
        $aside = KeptAppliedPolicy::read($kept);

        return new PolicyReviewDTO($notes->changes, $notes->checkedAt, $aside->covers($notes) ? $aside->at : null, $notes->text === $appliedText);
    }

    private function stored(string $key): ?string
    {
        $value = $this->settings->getStored($key);

        return $value === null ? null : (string) $value;
    }
}
