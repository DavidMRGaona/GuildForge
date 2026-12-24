<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Application\Analytics\Services\AnalyticsConfigurationInterface;
use App\Application\Realtime\Services\RealtimeConfigurationInterface;
use App\Application\Security\Services\ContentSecurityPolicySourcesInterface;
use App\Infrastructure\Seo\CloudinaryImageUrlBuilder;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The security headers of every page: prepended to the web group and first in the panel's own
 * middleware (core#932, `forPanel()`), so the site and the panel share one policy; the panel's only
 * adds blob workers (workerSrc()), OpenStreetMap's embedded map (frameSrc()) and requests to the
 * image host (connectSrc()). The web server adds none of them to the application's answers but
 * nosniff, which it sends once in place of this copy.
 */
final readonly class SecurityHeadersMiddleware
{
    /** The parameter the panel passes: its policy adds blob workers, the map preview frame and the image host */
    private const string PANEL = 'panel';

    /** OpenStreetMap's embedded map, the location preview of the panel's «Nosotros» settings */
    private const string PANEL_MAP_FRAME = 'https://www.openstreetmap.org';

    public function __construct(
        private ContentSecurityPolicySourcesInterface $sources,
        private RealtimeConfigurationInterface $realtime,
        private AnalyticsConfigurationInterface $analytics,
    ) {}

    /**
     * How the panel lists this middleware.
     */
    public static function forPanel(): string
    {
        return self::class.':'.self::PANEL;
    }

    public function handle(Request $request, Closure $next, ?string $context = null): Response
    {
        /** @var Response $response */
        $response = $next($request);

        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        // The camera only on a page that declared it (core#929)
        $response->headers->set('Permissions-Policy', AllowCameraOnThisPage::permissionsPolicy($request));

        if (! $this->hasOwnPolicy($response)) {
            $response->headers->set('Content-Security-Policy', $this->buildCsp($context === self::PANEL));
        }

        if ($request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }

    /**
     * A response that set its own policy (a stricter one for an uploaded file, for instance) keeps it.
     * A blank one is no policy at all, so it gets the site's.
     */
    private function hasOwnPolicy(Response $response): bool
    {
        return trim((string) $response->headers->get('Content-Security-Policy')) !== '';
    }

    private function buildCsp(bool $panel): string
    {
        $directives = [
            "default-src 'self'",
            $this->scriptSrc($panel),
            $this->styleSrc(),
            $this->imgSrc(),
            $this->fontSrc(),
            $this->connectSrc($panel),
            $this->frameSrc($panel),
            $this->workerSrc($panel),
            "manifest-src 'self'",
            "frame-ancestors 'none'",
            "base-uri 'self'",
            "form-action 'self'",
        ];

        return implode('; ', $directives);
    }

    /**
     * Livewire and Alpine.js (Filament) require unsafe-inline and unsafe-eval. Usage analytics'
     * origin (core#942) only while it is on: the site's whenever the site is measured, the
     * panel's only while the panel is measured too.
     */
    private function scriptSrc(bool $panel): string
    {
        $sources = "'self' 'unsafe-inline' 'unsafe-eval'";

        if (app()->environment('local')) {
            $sources .= ' http://localhost:5173';
        }

        $analytics = $this->analyticsSource($panel, script: true);
        if ($analytics !== null) {
            $sources .= ' '.$analytics;
        }

        return "script-src {$sources}";
    }

    /**
     * Tailwind and Filament use inline styles.
     */
    private function styleSrc(): string
    {
        $sources = "'self' 'unsafe-inline'";

        if (app()->environment('local')) {
            $sources .= ' http://localhost:5173';
        }

        return "style-src {$sources}";
    }

    /**
     * blob: is the preview of an image picked in the browser before it is sent (proposal forms);
     * a blob URL is only ever created by the page's own scripts. Never in any other directive but the
     * panel's worker-src (workerSrc()).
     */
    private function imgSrc(): string
    {
        $sources = "'self' https://".CloudinaryImageUrlBuilder::HOST.' https://*.tile.openstreetmap.org data: blob:';

        if (app()->environment('local')) {
            $sources .= ' http://localhost:5173';
        }

        return "img-src {$sources}";
    }

    /**
     * The site serves its own fonts (resources/css/fonts.css, core#557). In development they come
     * from Vite's server, like the scripts and styles that ask for them (core#1279).
     */
    private function fontSrc(): string
    {
        $sources = "'self' data:";

        if (app()->environment('local')) {
            $sources .= ' http://localhost:5173';
        }

        return "font-src {$sources}";
    }

    /**
     * The site's own service worker at /sw.js (core#802), nothing else. The panel also lets workers
     * start from blob URLs: Filament's file upload (FilePond) builds its image previews in one, and
     * refused, the upload never finishes (core#932). A blob URL is only ever made by the page's own
     * scripts, and a service worker can never come from one.
     */
    private function workerSrc(bool $panel): string
    {
        return $panel ? "worker-src 'self' blob:" : "worker-src 'self'";
    }

    /**
     * Frames from the site itself, and from the exact https origins modules registered
     * (ContentSecurityPolicySourcesInterface): the players of content the reader chose to load.
     * The panel's also OpenStreetMap's embedded map, the location preview of the «Nosotros»
     * settings (core#932); the site draws its maps from tiles instead.
     */
    private function frameSrc(bool $panel): string
    {
        $origins = $this->sources->frameOrigins();
        if ($panel) {
            $origins = array_values(array_unique([self::PANEL_MAP_FRAME, ...$origins]));
        }

        return trim("frame-src 'self' ".implode(' ', $origins));
    }

    /**
     * Requests to the site itself and, only while real time is on (core#493), the configured
     * WebSocket origin (`wss://host[:port]`, validated by the configuration); usage analytics'
     * API under the same conditions as its script (scriptSrc()). The panel also reaches the image
     * host: Filament's file upload downloads the stored image with fetch(), and refused, the field
     * stays loading and the image can neither be removed nor changed (core#1267). The site only
     * shows its images, which img-src rules.
     */
    private function connectSrc(bool $panel): string
    {
        $sources = "'self'";

        if ($panel) {
            $sources .= ' https://'.CloudinaryImageUrlBuilder::HOST;
        }

        if (app()->environment('local')) {
            $sources .= ' http://localhost:5173 ws://localhost:5173';
        }

        $websocket = $this->realtime->connectSource();
        if ($websocket !== null) {
            $sources .= ' '.$websocket;
        }

        $analytics = $this->analyticsSource($panel, script: false);
        if ($analytics !== null) {
            $sources .= ' '.$analytics;
        }

        return "connect-src {$sources}";
    }

    /**
     * Umami's origin, or null while analytics is off or cannot be read: a failure never costs the
     * page its policy.
     */
    private function analyticsSource(bool $panel, bool $script): ?string
    {
        try {
            return $script ? $this->analytics->scriptSource($panel) : $this->analytics->connectSource($panel);
        } catch (\Throwable) {
            return null;
        }
    }
}
