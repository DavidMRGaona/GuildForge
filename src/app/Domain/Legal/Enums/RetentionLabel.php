<?php

declare(strict_types=1);

namespace App\Domain\Legal\Enums;

/**
 * The labels of the privacy policy that follow the retention periods set on «Privacidad»
 * (core#1061). A legal text holds the token; the public page replaces it when it is shown, so
 * the text never carries a number that the administration may change later.
 */
enum RetentionLabel: string
{
    /** How long a former member's record is kept, as an amount («6 años») */
    case FormerMembers = 'plazo_socios';

    /** The grace period of a self-service deletion, as an amount («14 días») */
    case DeletionGrace = 'plazo_baja';

    /** A whole clause: what happens to an account without activity (changes when the period is off) */
    case AccountInactivity = 'plazo_inactividad';

    /** A whole clause: what happens to the personal data of guests (changes when the period is off) */
    case GuestAnonymization = 'plazo_invitados';

    public function token(): string
    {
        return '{{'.$this->value.'}}';
    }

    public function isClause(): bool
    {
        return $this === self::AccountInactivity || $this === self::GuestAnonymization;
    }

    /**
     * @return list<string>
     */
    public static function tokens(): array
    {
        return array_map(static fn (self $label): string => $label->token(), self::cases());
    }
}
