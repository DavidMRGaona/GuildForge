<?php

declare(strict_types=1);

namespace App\Application\EventParticipants\DTOs;

/**
 * A guest's registration whose data a module has just erased, with the address it held until then:
 * the last chance to know that it was the same person as another one in the event (core#1281). Never
 * stored, logged or queued: the address is what was erased.
 */
final readonly class ErasedEventGuestDTO
{
    public function __construct(
        /** The registration, by an id the module chooses */
        public string $reference,
        public string $eventId,
        #[\SensitiveParameter]
        public string $email,
    ) {}
}
