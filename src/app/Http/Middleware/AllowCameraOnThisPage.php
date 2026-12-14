<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Declares that the page answering this request opens the camera (a barcode scanner, core#929):
 * the `Permissions-Policy` then says `camera=(self)` instead of `camera=()`. It only marks the
 * request; the mark lives in the request attributes, which nothing the browser sends can fill.
 *
 * Site routes add the alias (`->middleware('camera')`); Filament pages list the class in
 * `$routeMiddleware`. Only on the exact pages that open the camera (docs/modules/camera.md).
 */
final class AllowCameraOnThisPage
{
    public const string ALIAS = 'camera';

    public const string ATTRIBUTE = 'security.camera_allowed';

    private const string CLOSED = 'camera=(), microphone=(), geolocation=(self)';

    private const string OPEN = 'camera=(self), microphone=(), geolocation=(self)';

    public function handle(Request $request, Closure $next): Response
    {
        $request->attributes->set(self::ATTRIBUTE, true);

        /** @var Response $response */
        $response = $next($request);

        return $response;
    }

    /**
     * The `Permissions-Policy` for the answer to this request, for the site and the panel alike:
     * the camera for the site itself only on a page that declared it, never for anyone else; the
     * microphone always closed and geolocation always the site's.
     */
    public static function permissionsPolicy(Request $request): string
    {
        return $request->attributes->get(self::ATTRIBUTE) === true ? self::OPEN : self::CLOSED;
    }
}
