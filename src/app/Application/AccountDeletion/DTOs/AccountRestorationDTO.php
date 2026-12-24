<?php

declare(strict_types=1);

namespace App\Application\AccountDeletion\DTOs;

use App\Domain\AccountDeletion\Enums\AccountRestorationOutcome;

/** What came of restoring a deactivated account (core#1271) */
final readonly class AccountRestorationDTO
{
    /**
     * @param  list<string>  $droppedRoles  visible names of the roles it came back without: they reached their maximum of people
     */
    public function __construct(
        public AccountRestorationOutcome $outcome,
        public array $droppedRoles = [],
    ) {}

    public function isRestored(): bool
    {
        return $this->outcome === AccountRestorationOutcome::Restored;
    }
}
