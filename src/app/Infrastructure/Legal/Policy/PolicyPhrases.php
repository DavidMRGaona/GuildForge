<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Policy;

use App\Application\Legal\DTOs\PolicyPiecesDTO;
use App\Domain\Legal\Enums\PolicyListSlot;
use App\Domain\Legal\Text\PolicyEnumeration;

/**
 * The phrases the modules put in the gaps of the privacy policy, by slot (core#1285). The modules come in the
 * order the core reads them (by name), each module's phrases in its own order, and a phrase said by several
 * modules is said once (PolicyEnumeration). Always Spanish: the policy is assembled in one language.
 *
 * @internal
 */
final readonly class PolicyPhrases
{
    /** @var array<string, list<string>> */
    private array $bySlot;

    /**
     * @param  list<PolicyPiecesDTO>  $modules  sorted by module name
     */
    public function __construct(array $modules)
    {
        $bySlot = [];

        foreach ($modules as $pieces) {
            foreach ($pieces->listItems as $item) {
                $bySlot[$item->slot->value][] = $item->text;
            }
        }

        $this->bySlot = array_map(static fn (array $phrases): array => array_values(array_unique($phrases)), $bySlot);
    }

    /**
     * @return list<string>
     */
    public function of(PolicyListSlot $slot): array
    {
        return $this->bySlot[$slot->value] ?? [];
    }

    public function has(PolicyListSlot $slot): bool
    {
        return $this->of($slot) !== [];
    }

    public function hasPhrase(PolicyListSlot $slot, string $phrase): bool
    {
        return in_array($phrase, $this->of($slot), true);
    }

    /**
     * The phrases of a slot joined as the sentence reads: «a, b y c», or with «o» for alternatives. What the
     * core says itself goes first (`$before`), so it comes ahead of the modules' phrases.
     *
     * @param  list<string>  $before
     * @param  list<string>  $after
     */
    public function join(PolicyListSlot $slot, bool $alternatives = false, array $before = [], array $after = []): string
    {
        return PolicyEnumeration::join([...$before, ...$this->of($slot), ...$after], 'es', $alternatives);
    }
}
