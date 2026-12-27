<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Policy;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Legal\DTOs\LegalPageSnapshotDTO;
use App\Application\Legal\DTOs\PolicyAssemblyDTO;
use App\Application\Legal\Services\AssembledPolicyInterface;
use App\Application\Legal\Services\LegalPageVersionsInterface;
use App\Application\Legal\Services\LegalTextRendererInterface;
use App\Application\Legal\Services\LegalTextStoreInterface;
use App\Application\Legal\Services\PolicyAssemblyRunnerInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Legal\Enums\LegalVersionReason;
use App\Domain\Legal\Enums\PolicyNotAppliedReason;
use App\Domain\Legal\Enums\PrivacyPolicyMode;
use App\Domain\Legal\Exceptions\LegalHistoryNotWritableException;
use App\Domain\Legal\Exceptions\LegalTextChangedMeanwhileException;
use App\Domain\Legal\Exceptions\LegalTextNotReadableException;
use App\Domain\Legal\Exceptions\PolicyNotAppliedException;
use App\Infrastructure\Legal\PrivacyPolicyKeys;
use App\Infrastructure\Search\Observers\RefreshPageSearchDocumentsObserver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final readonly class AssembledPolicy implements AssembledPolicyInterface
{
    public function __construct(
        private PolicyAssemblyRunnerInterface $runner,
        private LegalTextStoreInterface $store,
        private LegalTextRendererInterface $renderer,
        private LegalPageVersionsInterface $versions,
        private SettingsServiceInterface $settings,
        private ImpersonationContextInterface $impersonation,
        private RefreshPageSearchDocumentsObserver $search,
    ) {}

    public function apply(string $seen, string $state, bool $gapsAccepted, ?string $actorId): PolicyAssemblyDTO
    {
        if ($this->impersonation->isActive()) {
            throw LegalHistoryNotWritableException::impersonating();
        }

        // Outside the transaction: it takes a while, and nobody waits for the locked rows meanwhile
        $assembly = $this->runner->assemble();

        if (! $assembly instanceof PolicyAssemblyDTO) {
            throw new PolicyNotAppliedException(PolicyNotAppliedReason::NotAssembled);
        }

        if (! $assembly->modulesRead) {
            throw new PolicyNotAppliedException(PolicyNotAppliedReason::ModulesUnread);
        }

        if (! hash_equals($assembly->fingerprint(), $seen)) {
            throw new PolicyNotAppliedException(PolicyNotAppliedReason::Changed);
        }

        if (! $assembly->isComplete() && ! $gapsAccepted) {
            throw new PolicyNotAppliedException(PolicyNotAppliedReason::GapsNotAccepted);
        }

        // One refresh of the search document for all the settings, and after the commit
        $this->search->hold();

        try {
            DB::transaction(fn () => $this->write($assembly, $state, $actorId));
        } finally {
            $this->search->release();
        }

        // Who applied it is in the history; here only that it happened
        Log::info('The assembled privacy policy was applied', ['actor_id' => $actorId, 'gaps' => count($assembly->gaps)]);

        return $assembly;
    }

    private function write(PolicyAssemblyDTO $assembly, string $state, ?string $actorId): void
    {
        $this->store->readForSave();
        $policy = $this->store->privacyPolicy();

        if (! hash_equals($policy->fingerprint(), $state)) {
            throw new LegalTextChangedMeanwhileException;
        }

        $before = $policy->inForce();
        $shownBefore = $this->renderer->renderReadableOrNull($before->content, $before->kind);
        $after = $policy->applying($assembly->html)->inForce();

        $this->settings->set(PrivacyPolicyKeys::APPLIED_TEXT, $assembly->html);
        $this->settings->set(PrivacyPolicyKeys::APPLIED_RECORD, AppliedPolicyRecord::encode($assembly, now()));
        $this->settings->set(PrivacyPolicyKeys::MODE, PrivacyPolicyMode::Assembled->value);

        $shownAfter = $this->renderer->renderReadableOrNull($after->content, $after->kind);

        if ($shownAfter === null) {
            throw new LegalTextNotReadableException([PrivacyPolicyKeys::SLUG]);
        }

        $this->versions->recordChange(
            PrivacyPolicyKeys::SLUG,
            $shownBefore === null ? null : new LegalPageSnapshotDTO($before->content, $before->published, $shownBefore, $before->kind),
            new LegalPageSnapshotDTO($after->content, $after->published, $shownAfter, $after->kind),
            $actorId,
            LegalVersionReason::Applied,
        );
    }
}
