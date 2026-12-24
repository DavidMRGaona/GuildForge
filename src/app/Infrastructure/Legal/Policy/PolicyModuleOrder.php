<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Policy;

use App\Application\Legal\DTOs\PolicyPiecesDTO;

/**
 * The order the core puts the modules in the privacy policy (core#1285): the one of the policy reviewed in
 * core#1061, so the text reads the same whatever the name a module goes by. It rules the blocks of section 5
 * (each module's blocks come after the block of the core named in SECTION_FIVE), the lines of the other
 * sections and the order of what the modules list in a gap. A module the core does not know goes after the
 * known ones, by name, so the order is the same every time.
 *
 * @internal
 */
final class PolicyModuleOrder
{
    /**
     * The sequence of section 5: a string is a block of the core, a list holds the modules whose blocks come
     * next. The core's blocks are written by PolicyWriter under these names.
     *
     * @var list<string|list<string>>
     */
    public const array SECTION_FIVE = [
        'account',
        'registrations',
        ['memberships', 'event-registrations', 'game-tables', 'tournaments', 'venue-bookings'],
        'duplicateGuard',
        ['contacts', 'channel-notifications', 'achievements', 'transparency'],
        'proposals',
        ['announcements'],
        'coexistence',
        'requests',
        'rolesHistory',
        'managed',
        ['treasury', 'newsletter', 'surveys'],
        'contactMessages',
        ['forum'],
        'privateMessages',
        'photographs',
        'notices',
        'security',
        ['cookie-consent'],
        'measurement',
        ['inventory'],
    ];

    /**
     * @return list<string> the modules the core knows, in order
     */
    public static function known(): array
    {
        $known = [];

        foreach (self::SECTION_FIVE as $step) {
            if (is_array($step)) {
                array_push($known, ...$step);
            }
        }

        return $known;
    }

    /**
     * @param  list<PolicyPiecesDTO>  $modules
     * @return list<PolicyPiecesDTO> the known ones in the core's order, then the others by name
     */
    public static function sort(array $modules): array
    {
        $rank = array_flip(self::known());
        usort($modules, static fn (PolicyPiecesDTO $a, PolicyPiecesDTO $b): int => [$rank[$a->module] ?? PHP_INT_MAX, $a->module] <=> [$rank[$b->module] ?? PHP_INT_MAX, $b->module]);

        return $modules;
    }
}
