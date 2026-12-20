<?php

declare(strict_types=1);

namespace App\Application\EventParticipants\DTOs;

use InvalidArgumentException;

/**
 * Someone without an account who took part in an event, with the email address they confirmed.
 *
 * The reference is chosen by the source (its participant id, for instance) and must be stable
 * and unique within that source; the reader prefixes it with the source's module. The email is
 * only used to reach the person, never shown to anybody else.
 */
final readonly class EventGuestDTO
{
    public function __construct(
        public string $reference,
        public string $displayName,
        #[\SensitiveParameter]
        public string $email,
    ) {
        if (trim($reference) === '') {
            throw new InvalidArgumentException('An event guest needs a reference.');
        }

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException("Event guest '{$reference}' has no valid email address.");
        }
    }
}
