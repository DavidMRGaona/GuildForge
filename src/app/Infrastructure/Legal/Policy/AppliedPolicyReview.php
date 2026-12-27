<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Policy;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Legal\DTOs\PolicyAssemblyDTO;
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
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * See AppliedPolicyReviewInterface. Two settings: what the last check found (AppliedPolicyReviewNotes) and the changes
 * put aside. Applying empties both (AssembledPolicy).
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

        $secondLook = false;
        $outcome = DB::transaction(function () use ($applied, $now, &$secondLook): PolicyReviewOutcome {
            // Applying and saving lock the same rows, so none of them happens between looking and noting
            $this->store->readForSave();

            if ($this->applied() !== $applied) {
                return PolicyReviewOutcome::Outdated;
            }

            $found = AppliedPolicyComparison::changes($this->store->privacyPolicy()->appliedText, $this->stored(PrivacyPolicyKeys::APPLIED_RECORD), $now);

            if ($found === null) {
                return PolicyReviewOutcome::Unknown;
            }

            $before = AppliedPolicyReviewNotes::read($this->stored(PrivacyPolicyKeys::REVIEW));
            $after = $before->after($found, now()->toDateTimeImmutable(), self::MAY_PASS_SECONDS);
            $secondLook = array_diff_key($after->waiting, $before->waiting) !== [];

            if ($after->keys() !== $before->keys() || $after->waiting !== $before->waiting || (int) $before->checkedAt?->getTimestamp() <= now()->getTimestamp() - self::NOTE_AGAIN_SECONDS) {
                $this->settings->set(PrivacyPolicyKeys::REVIEW, $after->encode());
            }

            return PolicyReviewOutcome::Done;
        });

        if ($secondLook) {
            ReviewAppliedPolicyJob::ask(secondLook: true);
        }

        return $outcome;
    }

    public function status(): PolicyReviewDTO
    {
        return $this->store->privacyPolicy()->usesAssembled()
            ? $this->describe($this->stored(PrivacyPolicyKeys::REVIEW), $this->stored(PrivacyPolicyKeys::REVIEW_KEPT))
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

            $keys = array_map(static fn ($change): string => $change->key(), $status->changes);
            $this->settings->set(PrivacyPolicyKeys::REVIEW_KEPT, json_encode([
                'at' => now()->format(DateTimeInterface::ATOM),
                'keys' => array_values(array_unique([...$this->keptKeys($this->stored(PrivacyPolicyKeys::REVIEW_KEPT))['keys'], ...$keys])),
            ], JSON_THROW_ON_ERROR));

            return count($keys);
        });

        if ($kept > 0) {
            Log::info('The applied privacy policy was kept over what the site does now', ['actor_id' => $actorId, 'changes' => $kept]);
        }

        return $kept > 0;
    }

    private function describe(mixed $review, mixed $kept): PolicyReviewDTO
    {
        $notes = AppliedPolicyReviewNotes::read($review);
        $aside = $this->keptKeys($kept);

        return new PolicyReviewDTO(
            $notes->changes,
            $notes->checkedAt,
            $notes->changes !== [] && array_diff($notes->keys(), $aside['keys']) === [] ? $aside['at'] : null,
        );
    }

    /**
     * @return array{keys: list<string>, at: DateTimeImmutable|null} nothing when it cannot be read, so the notice comes back
     */
    private function keptKeys(mixed $stored): array
    {
        try {
            $data = json_decode((string) $stored, true, flags: JSON_THROW_ON_ERROR);

            return ['keys' => array_values(array_map(strval(...), $data['keys'])), 'at' => new DateTimeImmutable($data['at'])];
        } catch (Throwable) {
            return ['keys' => [], 'at' => null];
        }
    }

    private function stored(string $key): ?string
    {
        $value = $this->settings->getStored($key);

        return $value === null ? null : (string) $value;
    }
}
