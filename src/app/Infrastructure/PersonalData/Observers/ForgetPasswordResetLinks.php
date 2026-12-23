<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Observers;

use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\PasswordResetLinks;

/**
 * A link to reset the password goes with the address it was asked for (core#1204): once the account has
 * another one or is deleted for good, nothing would tell whose the row was. So only the address an account
 * has now can have one. A pending address never does, and may be somebody else's.
 */
final readonly class ForgetPasswordResetLinks
{
    public function __construct(private PasswordResetLinks $links) {}

    public function updated(UserModel $user): void
    {
        $previous = $user->getOriginal('email');

        if ($user->wasChanged('email') && is_string($previous)) {
            $this->links->forget($previous);
        }
    }

    public function forceDeleting(UserModel $user): void
    {
        $this->links->forget($user->email);
    }
}
