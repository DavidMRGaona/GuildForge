<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The panel's `Permissions-Policy` (core#929). The panel is not in the web group, so it never gets
 * SecurityHeadersMiddleware; without this header the browser lets every panel page use the camera.
 * Only this header: the rest of the panel's headers are not decided here. First in the panel's
 * middleware, so every answer carries it.
 */
final class PanelPermissionsPolicy
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        $response->headers->set('Permissions-Policy', AllowCameraOnThisPage::permissionsPolicy($request));

        return $response;
    }
}
