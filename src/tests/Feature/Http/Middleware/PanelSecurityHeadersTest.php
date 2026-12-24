<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Middleware;

use App\Application\Security\Services\ContentSecurityPolicySourcesInterface;
use App\Http\Middleware\SecurityHeadersMiddleware;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Filament\AdminPanel;
use Tests\TestCase;

/**
 * The panel carries the site's security headers (core#932): until then it sent only its
 * Permissions-Policy (core#929) and no Content-Security-Policy at all.
 */
final class PanelSecurityHeadersTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_the_panel_login_carries_every_security_header(): void
    {
        $this->assertSecurityHeaders($this->get('/admin/login')->assertOk());
    }

    public function test_an_authenticated_panel_page_carries_every_security_header(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());

        $this->assertSecurityHeaders($this->get(AdminPanel::get()->getUrl() ?? '/admin')->assertOk());
    }

    public function test_a_panel_answer_another_middleware_ends_early_carries_them_too(): void
    {
        // A guest sent to the login page: the redirect leaves before the page is built
        $response = $this->get('/admin')->assertRedirect();

        $this->assertSecurityHeaders($response);
    }

    public function test_the_panel_sends_the_site_policy_with_its_own_three_additions_alone(): void
    {
        $site = (string) $this->get('/')->headers->get('Content-Security-Policy');
        $panel = (string) $this->get('/admin/login')->headers->get('Content-Security-Policy');

        $this->assertStringContainsString("worker-src 'self';", $site);
        $this->assertStringContainsString("frame-src 'self';", $site);
        $this->assertStringContainsString("connect-src 'self';", $site);
        $this->assertSame(
            str_replace(
                ["worker-src 'self';", "frame-src 'self';", "connect-src 'self';"],
                [
                    "worker-src 'self' blob:;",
                    "frame-src 'self' https://www.openstreetmap.org;",
                    "connect-src 'self' https://res.cloudinary.com;",
                ],
                $site,
            ),
            $panel,
        );
    }

    public function test_the_panel_lets_the_about_page_settings_show_their_map_preview(): void
    {
        // «Nosotros» previews the location in OpenStreetMap's embedded map; the site draws tiles instead
        $panel = (string) $this->get('/admin/login')->headers->get('Content-Security-Policy');
        $site = (string) $this->get('/')->headers->get('Content-Security-Policy');

        $this->assertStringContainsString("frame-src 'self' https://www.openstreetmap.org;", $panel);
        $this->assertStringNotContainsString('https://www.openstreetmap.org', $site);
    }

    public function test_the_panel_lets_file_uploads_fetch_the_image_already_stored(): void
    {
        // Filament's file upload downloads the stored image with fetch(), which connect-src rules, not
        // img-src; refused, the field stays loading and the image can neither be removed nor changed
        $panel = (string) $this->get('/admin/login')->headers->get('Content-Security-Policy');
        $site = (string) $this->get('/')->headers->get('Content-Security-Policy');

        $this->assertMatchesRegularExpression('#connect-src [^;]*https://res\.cloudinary\.com(;| )#', $panel);
        $this->assertDoesNotMatchRegularExpression('#connect-src [^;]*cloudinary#', $site);
    }

    public function test_the_panel_lets_file_uploads_build_their_previews_in_a_blob_worker(): void
    {
        // FilePond (Filament's file upload) builds image previews in a worker made from a blob URL;
        // refused, the upload never finishes
        $csp = (string) $this->get('/admin/login')->headers->get('Content-Security-Policy');

        $this->assertStringContainsString("worker-src 'self' blob:;", $csp);

        $withBlob = array_values(array_filter(
            array_map(trim(...), explode(';', $csp)),
            static fn (string $directive): bool => str_contains($directive, 'blob:'),
        ));
        $this->assertSame(['img-src', 'worker-src'], array_map(
            static fn (string $directive): string => explode(' ', $directive)[0],
            $withBlob,
        ));
    }

    public function test_the_panel_policy_keeps_its_own_scripts_styles_fonts_and_previews(): void
    {
        $csp = (string) $this->get('/admin/login')->headers->get('Content-Security-Policy');

        // Livewire and Alpine (Filament) need inline scripts and eval; Filament inline styles
        $this->assertStringContainsString("script-src 'self' 'unsafe-inline' 'unsafe-eval'", $csp);
        $this->assertStringContainsString("style-src 'self' 'unsafe-inline'", $csp);
        // Filament's Inter is served by the site itself (/fonts/filament)
        $this->assertStringContainsString("font-src 'self' data:;", $csp);
        // Media library and upload previews: Cloudinary, and blob: for a picked file
        $this->assertStringContainsString('img-src', $csp);
        $this->assertStringContainsString('https://res.cloudinary.com', $csp);
        $this->assertStringContainsString('blob:', $csp);
        $this->assertStringContainsString("frame-ancestors 'none'", $csp);
    }

    public function test_the_panel_policy_lists_the_frame_origins_modules_add(): void
    {
        app(ContentSecurityPolicySourcesInterface::class)->allowFrames(static fn (): array => ['https://player.example.com']);

        $csp = (string) $this->get('/admin/login')->headers->get('Content-Security-Policy');

        $this->assertStringContainsString("frame-src 'self' https://www.openstreetmap.org https://player.example.com;", $csp);
    }

    public function test_the_panel_sends_its_security_headers_before_any_other_of_its_middleware(): void
    {
        // First, so every answer of the panel carries them, also those another middleware ends early
        $ownMiddleware = array_values(array_filter(
            AdminPanel::get()->getMiddleware(),
            static fn (string $middleware): bool => ! str_starts_with($middleware, 'panel:'),
        ));

        $this->assertSame(SecurityHeadersMiddleware::forPanel(), $ownMiddleware[0] ?? null);
    }

    public function test_the_panel_sends_each_header_once(): void
    {
        $response = $this->get('/admin/login');

        foreach (['X-Frame-Options', 'X-Content-Type-Options', 'Referrer-Policy', 'Permissions-Policy', 'Content-Security-Policy'] as $header) {
            $this->assertCount(1, $response->headers->all(strtolower($header)), $header);
        }
    }

    /**
     * @param  TestResponse<Response>  $response
     */
    private function assertSecurityHeaders(TestResponse $response): void
    {
        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=(self)');
        $this->assertNotSame('', trim((string) $response->headers->get('Content-Security-Policy')));
    }
}
