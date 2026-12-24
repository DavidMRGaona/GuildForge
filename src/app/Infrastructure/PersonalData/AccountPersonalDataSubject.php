<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData;

use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;

/**
 * Whose data an account may be handed (core#1055, core#1058): the account, and what was kept under its
 * address only once a link sent to it was followed. An address nobody confirmed may be somebody else's.
 */
final class AccountPersonalDataSubject
{
    /**
     * @throws \InvalidArgumentException when the verified address cannot be read: a copy without what is kept under it would look whole
     */
    public static function of(UserModel $user): PersonalDataSubject
    {
        return PersonalDataSubject::forAccount((string) $user->id, $user->email_verified_at === null ? null : $user->email);
    }
}
