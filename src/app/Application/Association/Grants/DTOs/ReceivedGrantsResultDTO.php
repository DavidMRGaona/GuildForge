<?php

declare(strict_types=1);

namespace App\Application\Association\Grants\DTOs;

use App\Application\Association\Grants\Enums\ReceivedGrantsOutcome;
use App\Domain\Activity\ActivityIdentifierRule;

/**
 * The grants received, as the reader found them (core#1026). Only a Read result is an answer: any
 * other has no grants and must never be shown or taken as "no grants", nor as the end of one a
 * consumer already knew.
 */
final readonly class ReceivedGrantsResultDTO
{
    /**
     * @param  string|null  $module  the module that answers, only when Read: the ids are its own, so
     *                               whoever keeps one keeps it with this name
     * @param  list<ReceivedGrantDTO>  $grants  in the provider's order
     */
    private function __construct(
        public ReceivedGrantsOutcome $outcome,
        public ?string $module,
        public array $grants,
    ) {}

    /**
     * @param  list<ReceivedGrantDTO>  $grants
     */
    public static function read(string $module, array $grants): self
    {
        return new self(ReceivedGrantsOutcome::Read, $module, $grants);
    }

    public static function notOffered(): self
    {
        return new self(ReceivedGrantsOutcome::NotOffered, null, []);
    }

    public static function unavailable(): self
    {
        return new self(ReceivedGrantsOutcome::Unavailable, null, []);
    }

    public function isRead(): bool
    {
        return $this->outcome === ReceivedGrantsOutcome::Read;
    }

    /**
     * Null says that it is not awarded any more only in a Read result of the module that gave the id.
     * A UUID is found in capitals too.
     */
    public function find(string $id): ?ReceivedGrantDTO
    {
        $id = ActivityIdentifierRule::stableId($id) ?? $id;

        return array_find($this->grants, static fn (ReceivedGrantDTO $grant): bool => $grant->id === $id);
    }
}
