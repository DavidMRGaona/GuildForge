<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Exports;

use App\Infrastructure\Persistence\Eloquent\Models\PersonalDataExportModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;

/**
 * Which password a copy was asked for with (core#1058): a keyed fingerprint of the stored hash, as the
 * pending two-factor sign-in keeps. A copy asked for with another one is worth nothing, whether or not
 * taking it away worked when the password changed. A hash stored again at sign-in (a new cost) counts
 * as another password too: the copy goes, never the other way round.
 */
final readonly class AccountPasswordMark
{
    /** Its own domain for the HMAC key, so it is never the same value as another use of the application key */
    private const string KEY_DOMAIN = 'data-export-password|';

    public function __construct(
        #[\SensitiveParameter] private string $key,
    ) {}

    public function of(UserModel $user): string
    {
        return hash_hmac('sha256', $user->getAuthPassword(), self::KEY_DOMAIN.$this->key);
    }

    /**
     * False with no account or no mark.
     */
    public function stillHolds(PersonalDataExportModel $export, ?UserModel $user): bool
    {
        return $user instanceof UserModel
            && $export->password_mark !== null
            && $this->isOf($user, $export->password_mark);
    }

    public function isOf(UserModel $user, #[\SensitiveParameter] string $mark): bool
    {
        return hash_equals($this->of($user), $mark);
    }
}
