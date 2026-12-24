<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData;

use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * An account whose data is erased, or previewed before erasing it (core#1055, core#1057): with its
 * address only once a link sent to it was followed. Unlike a copy of the data
 * (AccountPersonalDataSubject), a stored address that cannot be read stops nothing: the id alone.
 */
final class AccountErasureSubject
{
    public static function of(UserModel $user): PersonalDataSubject
    {
        $userId = (string) $user->id;

        try {
            return PersonalDataSubject::forAccount($userId, self::hasVerifiedAddress($user) ? $user->email : null);
        } catch (InvalidArgumentException) {
            Log::warning('The address of an account being anonymized cannot be read; it is erased by its id alone.', ['user_id' => $userId]);

            return PersonalDataSubject::forAccount($userId);
        }
    }

    /** The address is the person's: verified, and not the placeholder of an anonymized account */
    public static function hasVerifiedAddress(UserModel $user): bool
    {
        return $user->email_verified_at !== null && $user->anonymized_at === null;
    }
}
