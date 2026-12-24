<?php

declare(strict_types=1);

namespace App\Domain\Events;

/**
 * The account has a new password: changed by its owner, set with the link of a forgotten one or by the
 * administration in the panel. Dispatched once it is saved.
 */
final readonly class UserPasswordChanged
{
    public function __construct(
        public string $userId,
    ) {}
}
