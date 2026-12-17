<?php

declare(strict_types=1);

namespace Tests\Support\AnalyticsOther;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A real middleware whose namespace only starts like another's (`Tests\Support\Analytics`).
 */
final class SiblingMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }
}
