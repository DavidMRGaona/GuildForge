<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Enums;

/**
 * Who may open free conversations on the site. Off by default: only module conversations work.
 */
enum MessagingOpenTo: string
{
    case Off = 'off';
    /** Every account with a public name */
    case PublicNames = 'public_names';
    /** Only association members, both whoever writes and whoever receives */
    case AssociationMembers = 'association_members';

    /**
     * An unknown stored value closes free conversations.
     */
    public static function fromStored(mixed $value): self
    {
        return is_string($value) ? (self::tryFrom($value) ?? self::Off) : self::Off;
    }

    public function allowsFreeConversations(): bool
    {
        return $this !== self::Off;
    }
}
