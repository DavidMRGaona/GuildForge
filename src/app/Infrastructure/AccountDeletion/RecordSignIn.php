<?php

declare(strict_types=1);

namespace App\Infrastructure\AccountDeletion;

use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Auth\StatefulGuard;

/**
 * Laravel's own event (core#1060): the site and the panel, both after the second factor. A session brought
 * back by «remember me» is left to RecordAccountUse, which runs once the session was checked: Laravel's
 * cookie alone says nothing about the second factor.
 */
final readonly class RecordSignIn
{
    public function __construct(
        private AccountUse $use,
        private AuthFactory $auth,
    ) {}

    public function handle(Login $event): void
    {
        $guard = $this->auth->guard($event->guard);
        $restored = $guard instanceof StatefulGuard && $guard->viaRemember();

        if ($event->user instanceof UserModel && ! $restored) {
            $this->use->signedIn($event->user);
        }
    }
}
