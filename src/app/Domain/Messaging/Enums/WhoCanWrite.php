<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Enums;

/**
 * Each person's «Quién puede escribirme» (core#903): who may open a free conversation with them or
 * add them to one. Conversations that already exist go on, and conversations of modules are always
 * allowed to their participants.
 */
enum WhoCanWrite: string
{
    case Anyone = 'anyone';
    /** Only association members */
    case AssociationMembers = 'association_members';
    /** Nobody outside the conversations of activities */
    case Nobody = 'nobody';

    /**
     * No row, or a value nobody knows, is the default.
     */
    public static function fromStored(mixed $value): self
    {
        return is_string($value) ? (self::tryFrom($value) ?? self::Anyone) : self::Anyone;
    }
}
