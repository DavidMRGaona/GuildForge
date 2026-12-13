<?php

declare(strict_types=1);

namespace App\Application\Messaging\DTOs;

/**
 * The latest page of a conversation for one reader.
 */
final readonly class ThreadDTO
{
    /**
     * @param  list<PersonDTO>  $others  the other participants
     * @param  list<EntryDTO>  $entries  in order, oldest first
     */
    public function __construct(
        public string $id,
        /** ConversationKind value */
        public string $kind,
        public ?string $title,
        public array $others,
        public array $entries,
        public bool $hasOlder,
        public int $lastNumber,
        public WriteStateDTO $write,
        /** Free conversations take people and let them leave */
        public bool $canManagePeople,
    ) {}
}
