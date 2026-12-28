<?php

declare(strict_types=1);

namespace App\Http\Support;

use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Who sends a Livewire request (core#1351): the panel is the only part of the site that uses it, so
 * whoever cannot open it needs no more than the sign-in form.
 */
enum LivewireCaller
{
    /** Not signed in, or the session is over */
    case Guest;

    /** Signed in, with an account that cannot open the panel now */
    case Outsider;

    case PanelUser;

    /** While impersonating, the impersonated account is the one that counts. A check that fails is thrown */
    public static function of(Request $request): self
    {
        // Asked for by the rate limit and by the limits of the request, both once the account is settled
        $known = $request->attributes->get(self::class);

        if ($known instanceof self) {
            return $known;
        }

        $caller = self::ask($request);
        $request->attributes->set(self::class, $caller);

        return $caller;
    }

    /** What whoever is not let through is told: the panel explains each status with a notice (AdminPanelProvider) */
    public function refusal(): HttpException
    {
        return $this === self::Guest
            ? new HttpException(Response::HTTP_UNAUTHORIZED, 'The session is over.')
            : new HttpException(Response::HTTP_FORBIDDEN, 'This account cannot open the panel.');
    }

    private static function ask(Request $request): self
    {
        $user = $request->user();

        return match (true) {
            $user === null => self::Guest,
            $user->canAccessPanel(Filament::getDefaultPanel()) => self::PanelUser,
            default => self::Outsider,
        };
    }
}
