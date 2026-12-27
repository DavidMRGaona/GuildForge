<?php

declare(strict_types=1);

namespace App\Filament\Support\LegalPolicy;

use App\Application\Content\Services\RichTextSanitizerInterface;
use App\Application\Legal\DTOs\PolicyAssemblyDTO;
use App\Application\Legal\DTOs\PolicyChangeDTO;
use App\Application\Legal\DTOs\PolicyGapDTO;
use App\Application\Legal\DTOs\PolicyModuleTextDTO;
use App\Application\Legal\DTOs\PrivacyPolicyStateDTO;
use App\Application\Legal\Services\AppliedPolicyReviewInterface;
use App\Application\Legal\Services\LegalTextRendererInterface;
use App\Application\Modules\Services\UninstalledModulesInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Content\Enums\EditorImageOrigin;
use App\Domain\Legal\Enums\LegalTextKind;
use App\Domain\Legal\Enums\PolicyChangeKind;
use App\Domain\Legal\Enums\PolicyGapReason;
use App\Domain\Legal\Text\LegalDiffBlock;
use App\Domain\Legal\Text\LegalTextDiff;
use App\Domain\Modules\Repositories\ModuleRepositoryInterface;
use App\Domain\Modules\ValueObjects\ModuleName;
use App\Infrastructure\Legal\Policy\AppliedPolicyRecord;
use App\Infrastructure\Legal\PrivacyPolicyKeys;
use DateTimeImmutable;
use Throwable;

/**
 * What the panel says of the assembled privacy policy (core#1286): the last one applied, the one that would come out
 * now, what changes between them and what is missing. Both as the page would show them, with the data filled in.
 */
final readonly class AssembledPolicyPanel
{
    public function __construct(
        private LegalTextRendererInterface $renderer,
        private RichTextSanitizerInterface $sanitizer,
        private SettingsServiceInterface $settings,
        private TimezoneServiceInterface $timezone,
        private ModuleRepositoryInterface $modules,
        private UninstalledModulesInterface $uninstalled,
        private AppliedPolicyReviewInterface $review,
    ) {}

    /**
     * @return array{failed: bool, loaded: bool, modulesRead: bool, inUse: bool, published: bool, willPublish: bool, appliedAt: ?string, applied: ?string, now: ?string, gaps: list<array{module: ?string, text: string}>, origins: list<array{module: string, text: string}>, same: bool, blocks: list<LegalDiffBlock>|null}
     */
    public function data(PrivacyPolicyStateDTO $policy, ?PolicyAssemblyDTO $assembly, bool $failed): array
    {
        $applied = $policy->hasApplied() ? $this->shown($policy->appliedText) : null;
        $now = $assembly instanceof PolicyAssemblyDTO && $assembly->modulesRead ? $this->shown($assembly->html) : null;
        $appliedAt = $policy->hasApplied() ? AppliedPolicyRecord::appliedAt($this->settings->getStored(PrivacyPolicyKeys::APPLIED_RECORD)) : null;
        $same = $applied !== null && $applied === $now;

        return [
            'failed' => $failed,
            'loaded' => $assembly instanceof PolicyAssemblyDTO,
            'modulesRead' => ! $assembly instanceof PolicyAssemblyDTO || $assembly->modulesRead,
            'inUse' => $policy->usesAssembled(),
            'published' => $policy->inForce()->published,
            'willPublish' => $policy->published && ! $policy->inForce()->published,
            'appliedAt' => $appliedAt instanceof DateTimeImmutable ? $this->timezone->format($appliedAt, 'd/m/Y H:i') : null,
            'applied' => $applied,
            'now' => $now,
            'gaps' => $this->gaps($assembly),
            'origins' => $this->origins($assembly),
            'same' => $same,
            'blocks' => $applied === null || $now === null || $same ? [] : LegalTextDiff::compare($applied, $now),
        ];
    }

    /**
     * What the applied policy no longer fits, in words (core#1287). Nothing when it fits.
     *
     * @param  PolicyAssemblyDTO|null  $now  the policy that would come out now, if it is at hand: it knows what stands in for a module that cannot be read
     * @return array{changes: list<array{module: string, text: string}>, unrecorded: bool, onlyGaps: bool, notice: bool, keptAt: ?string, checkedAt: ?string, fingerprint: string}
     */
    public function review(?PolicyAssemblyDTO $now = null): array
    {
        $gaps = [];

        foreach ($now->gaps ?? [] as $gap) {
            $gaps[$gap->module.' '.$gap->reason->value] = $this->explain($gap);
        }

        $status = $this->review->status();
        $names = AppliedPolicyRecord::names($this->settings->getStored(PrivacyPolicyKeys::APPLIED_RECORD));
        $day = fn (?DateTimeImmutable $moment): ?string => $moment instanceof DateTimeImmutable ? $this->timezone->format($moment, 'd/m/Y H:i') : null;
        $changes = [];
        $unrecorded = false;

        foreach ($status->changes as $change) {
            if ($change->kind === PolicyChangeKind::Unrecorded) {
                $unrecorded = true;

                continue;
            }

            $changes[] = [
                'module' => match (true) {
                    $change->module !== null => $this->moduleName($change->module, $names),
                    $change->kind === PolicyChangeKind::SiteText => (string) __('filament.pages.legal.policy.review.site'),
                    default => (string) __('filament.pages.legal.policy.review.statistics'),
                },
                'text' => $change->reason instanceof PolicyGapReason
                    ? $gaps[$change->module.' '.$change->reason->value] ?? (string) __('filament.pages.legal.policy.gaps.'.$change->reason->value)
                    : (string) __('filament.pages.legal.policy.review.kinds.'.$change->kind->value),
            ];
        }

        return [
            'changes' => $changes,
            'unrecorded' => $unrecorded,
            'onlyGaps' => array_filter($status->changes, static fn (PolicyChangeDTO $change): bool => ! $change->reason instanceof PolicyGapReason) === [],
            'notice' => $status->hasNotice(),
            'keptAt' => $day($status->keptAt),
            'checkedAt' => $day($status->checkedAt),
            'fingerprint' => $status->fingerprint(),
        ];
    }

    /**
     * Whose words the policy has for each module: its own, the copy kept of them or a general text of the core.
     *
     * @return list<array{module: string, text: string}>
     */
    private function origins(?PolicyAssemblyDTO $assembly): array
    {
        return array_map(fn (PolicyModuleTextDTO $text): array => [
            'module' => $this->moduleName($text->module),
            'text' => (string) __('filament.pages.legal.policy.origins.'.$text->origin->value.($text->version === null ? '_unknown' : ''), ['version' => $text->version ?? '']),
        ], $assembly->moduleTexts ?? []);
    }

    /**
     * What is missing or cannot be trusted, in words.
     *
     * @return list<array{module: ?string, text: string}>
     */
    public function gaps(?PolicyAssemblyDTO $assembly): array
    {
        return $assembly instanceof PolicyAssemblyDTO ? $this->inWords($assembly->gaps, $assembly->measurementRead) : [];
    }

    /**
     * The same of the policy that was applied, as it was noted then.
     *
     * @return list<array{module: ?string, text: string}>
     */
    public function appliedGaps(): array
    {
        $missing = AppliedPolicyRecord::missing($this->settings->getStored(PrivacyPolicyKeys::APPLIED_RECORD));

        return $missing === null
            ? [['module' => null, 'text' => (string) __('filament.pages.legal.policy.gaps.not_noted')]]
            : $this->inWords($missing['gaps'], $missing['measurementRead']);
    }

    /**
     * @param  list<PolicyGapDTO>  $gaps
     * @return list<array{module: ?string, text: string}>
     */
    private function inWords(array $gaps, bool $measurementRead): array
    {
        $words = array_map(fn (PolicyGapDTO $gap): array => ['module' => $this->moduleName($gap->module), 'text' => $this->explain($gap)], $gaps);

        if (! $measurementRead) {
            $words[] = ['module' => null, 'text' => (string) __('filament.pages.legal.policy.gaps.measurement')];
        }

        return $words;
    }

    private function explain(PolicyGapDTO $gap): string
    {
        $text = (string) __('filament.pages.legal.policy.gaps.'.$gap->reason->value);

        if (in_array($gap->reason, [PolicyGapReason::NoText, PolicyGapReason::KeptTextOutdated], true)) {
            return $text;
        }

        return $text.' '.__('filament.pages.legal.policy.gaps.'.match (true) {
            $gap->keptTextUsed => 'stands_kept',
            $gap->reserveUsed => 'stands_reserve',
            default => 'stands_nothing',
        });
    }

    /**
     * @param  array<string, string>  $names  the ones noted when the policy was applied, for a module that left nothing
     */
    private function moduleName(string $module, array $names = []): string
    {
        try {
            return $this->modules->findByName(new ModuleName($module))?->displayName() ?? $this->uninstalled->labels()[$module] ?? $names[$module] ?? $module;
        } catch (Throwable) {
            return $names[$module] ?? $module;
        }
    }

    private function shown(string $html): string
    {
        return $this->sanitizer->sanitize($this->renderer->render($html, LegalTextKind::Assembled), EditorImageOrigin::Legal);
    }
}
