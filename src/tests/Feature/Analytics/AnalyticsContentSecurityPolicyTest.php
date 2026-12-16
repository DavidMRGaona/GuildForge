<?php

declare(strict_types=1);

namespace Tests\Feature\Analytics;

use App\Application\Analytics\DTOs\AnalyticsInstallationDTO;
use App\Application\Analytics\Services\AnalyticsConfigurationInterface;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use RuntimeException;
use Tests\Support\Analytics\EnablesAnalytics;
use Tests\TestCase;

/**
 * Umami's origin in the security policy (core#942): only while it is on, and the panel's only while
 * the panel is measured.
 */
final class AnalyticsContentSecurityPolicyTest extends TestCase
{
    use EnablesAnalytics;
    use LazilyRefreshDatabase;

    public function test_the_site_policy_opens_to_umami_only_while_on(): void
    {
        $this->assertStringNotContainsString('umami.example.org', $this->sitePolicy());

        $this->installAnalytics();
        $this->assertStringNotContainsString('umami.example.org', $this->sitePolicy());

        $this->switchAnalytics(true);
        $policy = $this->sitePolicy();
        $this->assertMatchesRegularExpression("#script-src [^;]*https://umami\.example\.org#", $policy);
        $this->assertMatchesRegularExpression("#connect-src [^;]*https://umami\.example\.org#", $policy);
        // The recorder needs nothing else: no blob worker on the site
        $this->assertStringContainsString("worker-src 'self';", $policy);
    }

    public function test_an_incomplete_installation_never_opens_the_policy(): void
    {
        $this->enableAnalytics(['analytics.website_id' => 'not-a-uuid']);

        $this->assertStringNotContainsString('umami.example.org', $this->sitePolicy());
    }

    public function test_a_failing_configuration_never_opens_the_policy_nor_breaks_the_page(): void
    {
        $this->enableAnalytics();
        $this->app->instance(AnalyticsConfigurationInterface::class, new class implements AnalyticsConfigurationInterface
        {
            public function installation(): ?AnalyticsInstallationDTO
            {
                throw new RuntimeException('unavailable');
            }

            public function isIncomplete(): bool
            {
                return false;
            }

            public function enabled(): bool
            {
                throw new RuntimeException('unavailable');
            }

            public function site(): ?AnalyticsInstallationDTO
            {
                throw new RuntimeException('unavailable');
            }

            public function measuresPanel(): bool
            {
                throw new RuntimeException('unavailable');
            }

            public function capturesErrors(bool $panel): bool
            {
                throw new RuntimeException('unavailable');
            }

            public function heatmapPaths(): array
            {
                throw new RuntimeException('unavailable');
            }

            public function scriptSource(bool $panel): ?string
            {
                throw new RuntimeException('unavailable');
            }

            public function connectSource(bool $panel): ?string
            {
                throw new RuntimeException('unavailable');
            }
        });

        $response = $this->get('/');

        $response->assertOk();
        $this->assertStringNotContainsString('umami.example.org', (string) $response->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString("script-src 'self'", (string) $response->headers->get('Content-Security-Policy'));
    }

    public function test_an_api_apart_opens_connect_src_to_it_alone(): void
    {
        $this->enableAnalytics(['analytics.host_url' => 'https://collect.example.org']);

        $policy = $this->sitePolicy();
        $this->assertMatchesRegularExpression("#script-src [^;]*https://umami\.example\.org#", $policy);
        $this->assertDoesNotMatchRegularExpression("#script-src [^;]*collect\.example\.org#", $policy);
        $this->assertMatchesRegularExpression("#connect-src [^;]*https://collect\.example\.org#", $policy);
        $this->assertDoesNotMatchRegularExpression("#connect-src [^;]*umami\.example\.org#", $policy);
    }

    public function test_the_panel_policy_opens_only_while_the_panel_is_measured(): void
    {
        $this->enableAnalytics(measurePanel: false);
        $this->assertStringNotContainsString('umami.example.org', $this->panelPolicy());

        $this->switchAnalytics(true, measurePanel: true);
        $this->assertStringContainsString('https://umami.example.org', $this->panelPolicy());

        $this->enableAnalytics(['analytics.panel_website_id' => null]);
        $this->assertStringNotContainsString('umami.example.org', $this->panelPolicy());
    }

    private function sitePolicy(): string
    {
        return (string) $this->get('/')->headers->get('Content-Security-Policy');
    }

    private function panelPolicy(): string
    {
        $admin = UserModel::factory()->admin()->create();

        return (string) $this->actingAs($admin)->get('/admin')->headers->get('Content-Security-Policy');
    }
}
