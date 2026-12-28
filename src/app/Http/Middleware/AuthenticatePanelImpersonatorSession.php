<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Http\Middleware\Concerns\ChecksTheImpersonatorsSession;
use App\Http\Support\LivewireCaller;
use Filament\Http\Middleware\AuthenticateSession;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\Request;
use Livewire\Mechanisms\HandleRequests\HandleRequests;

/**
 * Filament's session check (panel middleware, run again by every Livewire request as
 * persistent middleware) aware of impersonation. Bound in place of the parent: Livewire
 * picks persistent middleware by the parent's class name, so the panel keeps naming it.
 *
 * A session that no longer holds (the password changed elsewhere) goes to the sign-in form when a page opens. On a
 * Livewire request it is told on the open page instead, which keeps what is written in it (core#1375).
 */
final class AuthenticatePanelImpersonatorSession extends AuthenticateSession
{
    use ChecksTheImpersonatorsSession;

    public function __construct(
        AuthFactory $auth,
        private readonly ImpersonationContextInterface $impersonation,
    ) {
        parent::__construct($auth);
    }

    /**
     * @param  Request  $request
     *
     * @throws AuthenticationException
     */
    protected function logout($request): void
    {
        try {
            parent::logout($request);
        } catch (AuthenticationException $exception) {
            throw app(HandleRequests::class)->isLivewireRoute() ? LivewireCaller::Guest->refusal() : $exception;
        }
    }
}
