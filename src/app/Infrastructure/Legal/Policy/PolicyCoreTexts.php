<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Policy;

use App\Application\Legal\DTOs\PolicyListItemDTO;
use App\Application\Legal\DTOs\PolicyPiecesDTO;
use App\Application\Legal\DTOs\PolicyUseDTO;
use App\Application\Legal\DTOs\UsageMeasurementDTO;
use App\Domain\Legal\Enums\PolicyListSlot;
use App\Domain\PersonalData\PersonalDataLegalBasis;

/**
 * Fingerprints of the core's own text in the assembled policy (core#1287), one for each part of it the site has: what
 * every site has (`base`), what comes with the phrases of a slot, what the core says in the gap `{{anunciado}}` of a use, and what comes with each
 * part of the measurement. Two
 * policies are compared by the parts both have, so a block a site does not have, or one that came with a module, is
 * never taken for a change of the core's text.
 *
 * @internal
 */
final class PolicyCoreTexts
{
    private const string PHRASE = 'algo';

    /** Slots that together write something neither writes alone */
    private const array TOGETHER = [
        [PolicyListSlot::Places, PolicyListSlot::Bookings],
        [PolicyListSlot::Places, PolicyListSlot::GuestOrigins],
    ];

    /**
     * @param  list<PolicyPiecesDTO>  $modules
     * @return array<string, string> part => fingerprint
     */
    public static function fingerprints(array $modules, UsageMeasurementDTO $usage): array
    {
        return array_map(static fn (string $text): string => hash('sha256', $text), self::parts($modules, $usage));
    }

    /**
     * Whatever the writer says of its own has to be in one of them: AppliedPolicyComparisonTest fails otherwise.
     *
     * @param  list<PolicyPiecesDTO>  $modules
     * @return array<string, string> part => a policy with only that part in it
     */
    public static function parts(array $modules, UsageMeasurementDTO $usage): array
    {
        $phrases = new PolicyPhrases($modules);
        $parts = ['base' => self::of([])];

        foreach (PolicyListSlot::cases() as $slot) {
            if ($phrases->has($slot)) {
                $parts[$slot->value] = self::of([$slot]);
            }
        }

        foreach (self::TOGETHER as [$one, $other]) {
            if ($phrases->has($one) && $phrases->has($other)) {
                $parts[$one->value.'+'.$other->value] = self::of([$one, $other]);
            }
        }

        if (self::announces($modules)) {
            $parts['announced_gap'] = self::written([new PolicyUseDTO('core.gap', 'Algo', 'Algo {{anunciado}}.', 'Algo.', [PersonalDataLegalBasis::Contract], 'Algo.', 'Algo.')]);
        }

        if ($usage->measured) {
            $parts['statistics'] = self::of([], new UsageMeasurementDTO(measured: true));

            foreach (['heatmaps', 'errors', 'panel'] as $part) {
                if ($usage->{$part}) {
                    $parts['statistics+'.$part] = self::of([], new UsageMeasurementDTO(...['measured' => true, $part => true]));
                }
            }
        }

        return $parts;
    }

    /**
     * Whether a module leaves the gap where the core says what it announces itself.
     *
     * @param  list<PolicyPiecesDTO>  $modules
     */
    private static function announces(array $modules): bool
    {
        foreach ($modules as $pieces) {
            foreach ($pieces->uses as $use) {
                if (str_contains($use->data, '{{anunciado}}')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  list<PolicyListSlot>  $slots
     */
    private static function of(array $slots, UsageMeasurementDTO $usage = new UsageMeasurementDTO): string
    {
        return self::written([], array_map(static fn (PolicyListSlot $slot): PolicyListItemDTO => new PolicyListItemDTO($slot, $slot->commonPhrase() ?? self::PHRASE), $slots), $usage);
    }

    /**
     * @param  list<PolicyUseDTO>  $uses
     * @param  list<PolicyListItemDTO>  $items
     */
    private static function written(array $uses, array $items = [], UsageMeasurementDTO $usage = new UsageMeasurementDTO): string
    {
        return (new PolicyWriter([new PolicyPiecesDTO('core', uses: $uses, listItems: $items)], $usage))->write();
    }
}
