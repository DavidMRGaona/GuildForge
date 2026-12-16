<?php

declare(strict_types=1);

namespace Tests\Support\Analytics;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A middleware the analytics rules know nothing about: it may well refuse guests.
 */
final class UnclassifiedMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }
}
