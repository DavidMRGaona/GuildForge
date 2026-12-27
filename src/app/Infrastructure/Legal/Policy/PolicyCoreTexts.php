<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Policy;

use App\Application\Legal\DTOs\PolicyListItemDTO;
use App\Application\Legal\DTOs\PolicyPiecesDTO;
use App\Application\Legal\DTOs\UsageMeasurementDTO;
use App\Domain\Legal\Enums\PolicyListSlot;

/**
 * Fingerprints of the core's own text in the assembled policy (core#1287), one for each part of it the site has: what
 * every site has (`base`), what comes with the phrases of a slot, and what comes with each part of the measurement. Two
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
     * @param  list<PolicyListSlot>  $slots
     */
    private static function of(array $slots, UsageMeasurementDTO $usage = new UsageMeasurementDTO): string
    {
        $items = array_map(static fn (PolicyListSlot $slot): PolicyListItemDTO => new PolicyListItemDTO($slot, $slot->commonPhrase() ?? self::PHRASE), $slots);

        return hash('sha256', (new PolicyWriter([new PolicyPiecesDTO('core', listItems: $items)], $usage))->write());
    }
}
