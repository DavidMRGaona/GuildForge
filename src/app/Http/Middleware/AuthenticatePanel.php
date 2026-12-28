<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Support\LivewireCaller;
use App\Infrastructure\Authorization\Services\TwoFactorPanelAccess;
use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate;
use Filament\Livewire\Notifications;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
use Throwable;

/**
 * Filament's panel authentication (core#772): a signed-in account kept out only because roles
 * that require two-factor authentication are paused goes to «Ajustes de la cuenta → Seguridad»
 * with a notice saying why, instead of the generic 403. Anything else (a guest, access granted,
 * another reason, a check that fails) is decided by Filament as always.
 *
 * A subclass rather than a middleware of its own: Laravel's middleware priority moves
 * Authenticate ahead of any middleware listed before it, which would then never run first.
 *
 * It also runs on every Livewire request of a page of the panel (core#1375). Livewire repeats a page's
 * middleware by the exact name of its class, so AdminPanelProvider declares this one persistent. Nobody is
 * sent elsewhere there: the browser would follow the redirect and lose what is written in the open page. It
 * answers with the status whose notice the panel shows (AdminPanelProvider), and the page stays as it is.
 */
final class AuthenticatePanel extends Authenticate
{
    /**
     * @param  Request  $request
     * @param  array<string>  $guards
     */
    protected function authenticate($request, array $guards): void
    {
        if (app(HandleRequests::class)->isLivewireRoute()) {
            $this->refuseOutsiders($request);

            return;
        }

        if ($this->pausedOnlyByTwoFactor()) {
            throw new HttpResponseException(redirect()
                ->route('profile.show', ['tab' => 'seguridad'])
                ->with('warning', __('two_factor.roles.panel_paused')));
        }

        parent::authenticate($request, $guards);
    }

    /**
     * A check that throws is an error of the site, and nobody is let through.
     */
    private function refuseOutsiders(Request $request): void
    {
        $caller = LivewireCaller::of($request);

        if ($caller !== LivewireCaller::PanelUser && ! $this->onlyDrawsNotices($request)) {
            throw $caller->refusal();
        }
    }

    /**
     * The notice that explains a refusal is itself drawn by a request of the panel's notices, which hold only what
     * the browser and its session gave them. Every component of the request has to be that one, since Livewire runs
     * this once for all those of a page. A forged name gets nowhere: Livewire checks each snapshot's signature.
     */
    private function onlyDrawsNotices(Request $request): bool
    {
        $components = $request->json('components');

        if (! is_array($components) || $components === []) {
            return false;
        }

        $notices = app('livewire.factory')->resolveComponentName(Notifications::class);

        foreach ($components as $component) {
            $snapshot = is_array($component) ? ($component['snapshot'] ?? null) : null;
            $decoded = is_string($snapshot) ? json_decode($snapshot, true) : null;

            if (! is_array($decoded) || ! is_array($decoded['memo'] ?? null) || ($decoded['memo']['name'] ?? null) !== $notices) {
                return false;
            }
        }

        return true;
    }

    /**
     * Fails closed to Filament's own answer: a check that throws never opens anything.
     */
    private function pausedOnlyByTwoFactor(): bool
    {
        try {
            $user = Filament::auth()->user();

            return $user !== null && app(TwoFactorPanelAccess::class)->pausedOnlyByTwoFactor($user);
        } catch (Throwable) {
            return false;
        }
    }
}
