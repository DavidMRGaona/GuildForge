<?php

declare(strict_types=1);

namespace App\Application\AccountDeletion\DTOs;

/**
 * How a deactivation from the panel went (core#1317).
 */
final readonly class AccountDeactivationDTO
{
    /**
     * @param  bool  $deactivated  false when there was nothing to deactivate: somebody did it before, or its owner left meanwhile
     * @param  bool  $mailFailed  its owner was to be told and the mail will not leave, as far as it can be known now
     */
    public function __construct(
        public bool $deactivated,
        public bool $mailFailed = false,
    ) {}
}
