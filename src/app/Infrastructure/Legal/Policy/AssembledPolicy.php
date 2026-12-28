<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Policy;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Legal\DTOs\LegalPageSnapshotDTO;
use App\Application\Legal\DTOs\PolicyApplicationDTO;
use App\Application\Legal\DTOs\PolicyAssemblyDTO;
use App\Application\Legal\Services\AssembledPolicyInterface;
use App\Application\Legal\Services\LegalPageVersionsInterface;
use App\Application\Legal\Services\LegalTextRendererInterface;
use App\Application\Legal\Services\LegalTextStoreInterface;
use App\Application\Legal\Services\SharedPolicyAssemblyInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Legal\Enums\LegalVersionReason;
use App\Domain\Legal\Enums\PolicyNotAppliedReason;
use App\Domain\Legal\Enums\PrivacyPolicyMode;
use App\Domain\Legal\Exceptions\LegalHistoryNotWritableException;
use App\Domain\Legal\Exceptions\LegalTextChangedMeanwhileException;
use App\Domain\Legal\Exceptions\LegalTextNotReadableException;
use App\Domain\Modules\Repositories\ModuleRepositoryInterface;
use App\Domain\Modules\ValueObjects\ModuleName;
use App\Infrastructure\Legal\PrivacyPolicyKeys;
use App\Infrastructure\Search\Observers\RefreshPageSearchDocumentsObserver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final readonly class AssembledPolicy implements AssembledPolicyInterface
{
    /** With the process and the save, well below the 60 seconds a web request has */
    private const int WAIT_SECONDS = 10;

    public function __construct(
        private SharedPolicyAssemblyInterface $assemblies,
        private LegalTextStoreInterface $store,
        private LegalTextRendererInterface $renderer,
        private LegalPageVersionsInterface $versions,
        private SettingsServiceInterface $settings,
        private ImpersonationContextInterface $impersonation,
        private RefreshPageSearchDocumentsObserver $search,
        private ModuleRepositoryInterface $modules,
    ) {}

    public function apply(string $seen, string $state, bool $gapsAccepted, ?string $actorId): PolicyApplicationDTO
    {
        if ($this->impersonation->isActive()) {
            throw LegalHistoryNotWritableException::impersonating();
        }

        // Outside the transaction: it takes a while, and nobody waits for the locked rows meanwhile
        $answer = $this->assemblies->get(waitSeconds: self::WAIT_SECONDS);
        $assembly = $answer->assembly;

        if (! $assembly instanceof PolicyAssemblyDTO) {
            return PolicyApplicationDTO::refused($answer->busy ? PolicyNotAppliedReason::Busy : PolicyNotAppliedReason::NotAssembled);
        }

        if (! $assembly->modulesRead) {
            return PolicyApplicationDTO::refused(PolicyNotAppliedReason::ModulesUnread, $assembly);
        }

        if (! hash_equals($assembly->fingerprint(), $seen)) {
            return PolicyApplicationDTO::refused(PolicyNotAppliedReason::Changed, $assembly);
        }

        if (! $assembly->isComplete() && ! $gapsAccepted) {
            return PolicyApplicationDTO::refused(PolicyNotAppliedReason::GapsNotAccepted, $assembly);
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

        return PolicyApplicationDTO::applied($assembly);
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
        $this->settings->set(PrivacyPolicyKeys::APPLIED_RECORD, AppliedPolicyRecord::encode($assembly, now(), $this->names($assembly)));
        $this->settings->set(PrivacyPolicyKeys::MODE, PrivacyPolicyMode::Assembled->value);
        // It fits the site again, with what was missing accepted
        $this->settings->set(PrivacyPolicyKeys::REVIEW, (new AppliedPolicyReviewNotes(checkedAt: now()->toDateTimeImmutable()))->encode());
        $this->settings->set(PrivacyPolicyKeys::REVIEW_KEPT, '');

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

    /**
     * @return array<string, string>
     */
    private function names(PolicyAssemblyDTO $assembly): array
    {
        $names = [];

        foreach ($assembly->moduleTexts as $text) {
            try {
                $name = $this->modules->findByName(new ModuleName($text->module))?->displayName();
            } catch (Throwable) {
                $name = null;
            }

            if ($name !== null) {
                $names[$text->module] = $name;
            }
        }

        return $names;
    }
}
