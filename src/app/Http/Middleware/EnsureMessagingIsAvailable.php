<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Private messages are never seen while impersonating (core#902), in either mode: not even who
 * talks with whom. JSON callers get 403 `impersonating`; a page visit gets a page saying so.
 */
final readonly class EnsureMessagingIsAvailable
{
    public const string ERROR = 'impersonating';

    public function __construct(private ImpersonationContextInterface $impersonation) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->impersonation->isActive()) {
            return $next($request);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['error' => self::ERROR, 'message' => __('messaging.impersonating')], 403);
        }

        return Inertia::render('Messaging/Unavailable')->toResponse($request)->setStatusCode(403);
    }
}
