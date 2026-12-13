<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Enums;

/**
 * A participant is an account or a party a module resolves into its members at each moment.
 */
enum ParticipantKind: string
{
    case Account = 'account';
    case Party = 'party';
}
