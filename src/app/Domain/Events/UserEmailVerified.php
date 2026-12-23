<?php

declare(strict_types=1);

namespace App\Domain\Events;

/**
 * The address an account has now has just been verified: its verification link was followed, the link sent
 * to a new address was, or the panel created the account marked as verified. Dispatched after the change
 * commits, never for an address that already was verified.
 */
final readonly class UserEmailVerified
{
    public function __construct(
        public string $userId,
    ) {}
}
