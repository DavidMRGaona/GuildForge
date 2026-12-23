<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Infrastructure\AccountDeletion\AccountUse;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Writes down that the account signed in was used today (core#1060), for the sessions that last for days.
 * In the web group and the panel, after the session was checked and after ApplyImpersonation, which tells
 * whether it is really its owner.
 */
final readonly class RecordAccountUse
{
    public function __construct(private AccountUse $use) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof UserModel) {
            $this->use->seen($user);
        }

        return $next($request);
    }
}
