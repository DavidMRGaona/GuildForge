<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Policy;

use App\Application\Legal\DTOs\PolicyAssemblyDTO;
use App\Application\Legal\DTOs\PolicyChangeDTO;
use App\Application\Legal\DTOs\PolicyGapDTO;
use App\Application\Legal\DTOs\PolicyModuleTextDTO;
use App\Application\Legal\DTOs\UsageMeasurementDTO;
use App\Domain\Legal\Enums\PolicyChangeKind;
use App\Domain\Legal\Enums\PolicyTextOrigin;
use App\Domain\Legal\Text\LegalTextDiff;
use App\Domain\Legal\Text\LegalTextTargets;

/**
 * What the applied privacy policy no longer fits, piece by piece (core#1287). The words decide: another version, another
 * origin or another period with the same words is no change.
 *
 * @internal
 */
final class AppliedPolicyComparison
{
    /**
     * @param  string|null  $record  as AppliedPolicyRecord writes it
     * @return list<PolicyChangeDTO>|null null when what there is now could not be read well enough to conclude anything
     */
    public static function changes(string $appliedText, ?string $record, PolicyAssemblyDTO $now): ?array
    {
        if (! $now->modulesRead || ! $now->measurementRead) {
            return null;
        }

        $gaps = self::gaps($record, $now);

        if (self::sameText($appliedText, $now->html)) {
            return $gaps;
        }

        $made = AppliedPolicyRecord::madeOf($record);

        if ($made === null) {
            return [...$gaps, new PolicyChangeDTO(PolicyChangeKind::Unrecorded, self::textFingerprint($now->html))];
        }

        $reserveInstead = false;
        $modules = self::modules($made['texts'], $now, $gaps, $reserveInstead);
        $core = self::core($made['core'], $now->coreTexts);
        $statistics = self::statistics($made['usage'], $now->usage);
        $changes = [...$gaps, ...$modules];
        usort($changes, static fn (PolicyChangeDTO $a, PolicyChangeDTO $b): int => [$a->module, $a->reason?->value] <=> [$b->module, $b->reason?->value]);
        array_push($changes, ...$core, ...$statistics);

        // The core also decides the order and how phrases are joined, which belongs to no part of the text
        return $changes === [] && ! $reserveInstead
            ? [new PolicyChangeDTO(PolicyChangeKind::SiteText, self::textFingerprint($now->html))]
            : $changes;
    }

    /**
     * The ones there were not when it was applied. Without a record nobody knows, so all of them.
     *
     * @return list<PolicyChangeDTO>
     */
    private static function gaps(?string $record, PolicyAssemblyDTO $now): array
    {
        $id = static fn (PolicyGapDTO $gap): string => $gap->module.' '.$gap->reason->value;
        $known = array_map($id, AppliedPolicyRecord::missing($record)['gaps'] ?? []);
        $changes = [];

        foreach ($now->gaps as $gap) {
            if (! in_array($id($gap), $known, true)) {
                $changes[] = new PolicyChangeDTO(PolicyChangeKind::ModuleGap, $gap->cause.' '.($now->keptTextModules[$gap->module] ?? ''), $gap->module, $gap->reason);
            }
        }

        return $changes;
    }

    /**
     * @param  array<string, PolicyModuleTextDTO>  $then
     * @param  list<PolicyChangeDTO>  $gaps
     * @param  bool  $reserveInstead  whether the core's general text took the place of what a module said
     * @return list<PolicyChangeDTO>
     */
    private static function modules(array $then, PolicyAssemblyDTO $now, array $gaps, bool &$reserveInstead): array
    {
        // Already told, with why
        $told = array_map(static fn (PolicyChangeDTO $gap): ?string => $gap->module, $gaps);
        $texts = array_column($now->moduleTexts, null, 'module');
        $changes = [];

        foreach (array_keys($then + $texts) as $module) {
            $module = (string) $module;
            $was = $then[$module] ?? null;
            $is = $texts[$module] ?? null;

            if (in_array($module, $told, true) || $was?->fingerprint === $is?->fingerprint) {
                continue;
            }

            if ($was === null || $is === null) {
                $changes[] = $is === null
                    ? new PolicyChangeDTO(PolicyChangeKind::ModuleRemoved, (string) $was?->fingerprint, $module)
                    : new PolicyChangeDTO(PolicyChangeKind::ModuleAdded, $is->fingerprint, $module);
            } elseif ($is->origin === PolicyTextOrigin::Reserve && $was->origin !== PolicyTextOrigin::Reserve) {
                // It was turned off with no copy of its text: what was applied is closer to what it did
                $reserveInstead = true;
            } else {
                $changes[] = new PolicyChangeDTO(PolicyChangeKind::ModuleChanged, $is->fingerprint, $module);
            }
        }

        return $changes;
    }

    /**
     * @param  array<string, string>  $then
     * @param  array<string, string>  $now
     * @return list<PolicyChangeDTO>
     */
    private static function core(array $then, array $now): array
    {
        $changed = array_diff_assoc(array_intersect_key($now, $then), $then);

        return $changed === [] ? [] : [new PolicyChangeDTO(PolicyChangeKind::SiteText, hash('sha256', (string) json_encode($changed)))];
    }

    /**
     * @return list<PolicyChangeDTO>
     */
    private static function statistics(UsageMeasurementDTO $then, UsageMeasurementDTO $now): array
    {
        $kind = match (true) {
            $then == $now => null,
            ! $then->measured => PolicyChangeKind::StatisticsAdded,
            ! $now->measured => PolicyChangeKind::StatisticsRemoved,
            default => PolicyChangeKind::StatisticsChanged,
        };

        return $kind === null ? [] : [new PolicyChangeDTO($kind, (string) json_encode($now))];
    }

    public static function sameText(string $before, string $after): bool
    {
        return LegalTextDiff::same($before, $after) && LegalTextTargets::of($before) === LegalTextTargets::of($after);
    }

    /**
     * Of what the policy is made of, whatever it reads: what each module says, the parts of the core's text and what is
     * measured. When it is the same and the text is another, the core changed something that is in no part.
     */
    public static function composition(PolicyAssemblyDTO $now): string
    {
        $modules = array_map(static fn (PolicyModuleTextDTO $text): string => $text->fingerprint, array_column($now->moduleTexts, null, 'module'));
        $core = $now->coreTexts;
        ksort($modules);
        ksort($core);

        return hash('sha256', (string) json_encode([$modules, $core, $now->usage]));
    }

    public static function textFingerprint(string $html): string
    {
        return hash('sha256', (string) json_encode([LegalTextDiff::blocks($html), LegalTextTargets::of($html)]));
    }
}
