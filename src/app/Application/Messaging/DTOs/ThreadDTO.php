<?php

declare(strict_types=1);

namespace App\Application\Messaging\DTOs;

/**
 * The latest page of a conversation for one reader.
 */
final readonly class ThreadDTO
{
    /**
     * @param  list<PersonDTO>  $others  the other participants (a party shows as its label)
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
        /** The kind of thing a context conversation is about (core#905) */
        public ?string $contextLabel = null,
        /** The thing's page for this reader, a site path or https */
        public ?string $contextUrl = null,
        /** Why a context conversation was closed, as its module says it */
        public ?string $closedReason = null,
    ) {}
}
