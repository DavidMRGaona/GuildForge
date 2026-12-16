<?php

declare(strict_types=1);

namespace Tests\Feature\Analytics;

use App\Application\Analytics\DTOs\AnalyticsSettingsDTO;
use App\Application\Analytics\Services\AnalyticsConfigurationInterface;
use App\Application\Analytics\Services\AnalyticsSettingsServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Analytics\ValueObjects\AnalyticsPathPattern;
use App\Providers\AnalyticsServiceProvider;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Analytics\EnablesAnalytics;
use Tests\TestCase;

final class AnalyticsConfigurationTest extends TestCase
{
    use EnablesAnalytics;
    use LazilyRefreshDatabase;

    private function configuration(): AnalyticsConfigurationInterface
    {
        return app(AnalyticsConfigurationInterface::class);
    }

    public function test_it_is_off_without_any_setting(): void
    {
        config(['analytics.script_url' => null, 'analytics.website_id' => null, 'analytics.panel_website_id' => null]);

        $this->assertNull($this->configuration()->installation());
        $this->assertFalse($this->configuration()->enabled());
        $this->assertFalse($this->configuration()->isIncomplete());
        $this->assertNull($this->configuration()->scriptSource(false));
        $this->assertNull($this->configuration()->connectSource(false));
    }

    public function test_a_complete_installation_is_still_off_until_the_panel_switches_it_on(): void
    {
        $this->installAnalytics();

        $this->assertNotNull($this->configuration()->installation());
        $this->assertFalse($this->configuration()->enabled());
        $this->assertNull($this->configuration()->site());
        $this->assertNull($this->configuration()->scriptSource(false));
        $this->assertFalse($this->configuration()->measuresPanel());
    }

    public function test_installed_and_switched_on_it_is_on(): void
    {
        $this->enableAnalytics();

        $site = $this->configuration()->site();
        $this->assertNotNull($site);
        $this->assertSame(self::ANALYTICS_SCRIPT_URL, $site->scriptUrl);
        $this->assertSame(self::ANALYTICS_WEBSITE_ID, $site->websiteId);
        $this->assertSame('https://umami.example.org', $site->hostUrl);
        $this->assertSame('https://umami.example.org/recorder.js', $site->recorderUrl());
        $this->assertSame('https://umami.example.org', $this->configuration()->scriptSource(false));
        $this->assertSame('https://umami.example.org', $this->configuration()->connectSource(false));
        $this->assertTrue($this->configuration()->measuresPanel());
    }

    public function test_the_api_may_live_apart_from_the_script(): void
    {
        $this->enableAnalytics(['analytics.host_url' => 'https://collect.example.org:8443/umami/']);

        $this->assertSame('https://collect.example.org:8443/umami', $this->configuration()->site()?->hostUrl);
        $this->assertSame('https://umami.example.org', $this->configuration()->scriptSource(false));
        $this->assertSame('https://collect.example.org:8443', $this->configuration()->connectSource(false));
    }

    public function test_a_script_in_a_folder_keeps_its_recorder_next_to_it(): void
    {
        $this->enableAnalytics(['analytics.script_url' => 'https://example.org/stats/umami.js']);

        $site = $this->configuration()->site();
        $this->assertNotNull($site);
        $this->assertSame('https://example.org/stats/recorder.js', $site->recorderUrl());
        $this->assertSame('https://example.org/stats', $site->hostUrl);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidInstallations(): array
    {
        return [
            'no website' => [['analytics.website_id' => null]],
            'website not a uuid' => [['analytics.website_id' => 'site-1']],
            'no script' => [['analytics.script_url' => null]],
            'plain http script' => [['analytics.script_url' => 'http://umami.example.org/script.js']],
            'script with a query' => [['analytics.script_url' => 'https://umami.example.org/script.js?v=1']],
            'script with credentials' => [['analytics.script_url' => 'https://user:pass@umami.example.org/script.js']],
            'script not a javascript file' => [['analytics.script_url' => 'https://umami.example.org/']],
            'plain http api' => [['analytics.host_url' => 'http://umami.example.org']],
            'api with a fragment' => [['analytics.host_url' => 'https://umami.example.org/#x']],
            'panel website not a uuid' => [['analytics.panel_website_id' => 'panel']],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    #[DataProvider('invalidInstallations')]
    public function test_an_invalid_value_keeps_everything_off_and_is_reported(array $overrides): void
    {
        $this->enableAnalytics($overrides);

        $this->assertNull($this->configuration()->installation());
        $this->assertFalse($this->configuration()->enabled());
        $this->assertTrue($this->configuration()->isIncomplete());
        $this->assertNull($this->configuration()->scriptSource(false));
        $this->assertNull($this->configuration()->scriptSource(true));
    }

    public function test_plain_http_only_for_a_umami_on_this_machine_while_developing(): void
    {
        $this->enableAnalytics(['analytics.script_url' => 'http://localhost:3000/script.js']);
        $this->assertNull($this->configuration()->installation());

        config(['app.env' => 'local']);
        $this->assertSame('http://localhost:3000', $this->configuration()->scriptSource(false));

        config(['analytics.script_url' => 'http://umami.example.org/script.js']);
        $this->assertNull($this->configuration()->installation());
    }

    public function test_without_the_panel_website_only_the_site_is_measured(): void
    {
        $this->enableAnalytics(['analytics.panel_website_id' => null]);

        $this->assertTrue($this->configuration()->enabled());
        $this->assertFalse($this->configuration()->measuresPanel());
        $this->assertSame('https://umami.example.org', $this->configuration()->scriptSource(false));
        $this->assertNull($this->configuration()->scriptSource(true));
        $this->assertNull($this->configuration()->connectSource(true));
    }

    public function test_the_panel_can_be_left_out_from_the_panel(): void
    {
        $this->enableAnalytics(measurePanel: false);

        $this->assertTrue($this->configuration()->enabled());
        $this->assertFalse($this->configuration()->measuresPanel());
        $this->assertNull($this->configuration()->scriptSource(true));
    }

    public function test_heatmap_pages_come_from_the_installation_until_the_panel_saves_its_own(): void
    {
        $this->enableAnalytics(['analytics.heatmap_paths' => '/, /eventos, mal']);

        $this->assertSame(['/', '/eventos'], $this->paths());

        app(AnalyticsSettingsServiceInterface::class)->save(new AnalyticsSettingsDTO(
            enabled: true,
            measurePanel: true,
            heatmapPaths: ['/foro'],
        ));

        $this->assertSame(['/foro'], $this->paths());
    }

    public function test_heatmap_pages_that_may_name_somebody_are_left_out_with_a_warning(): void
    {
        $log = Log::spy();
        $this->enableAnalytics(['analytics.heatmap_paths' => '/, /miembros/*, /*, /eventos']);

        $this->assertSame(['/', '/eventos'], $this->paths());
        $this->assertSame(['/', '/eventos'], $this->paths());

        $log->shouldHaveReceived('warning')
            ->with('A heatmap page is left out: it may name somebody or something secret.', \Mockery::on(
                static fn (array $context): bool => $context === ['pattern_hash' => substr(sha1('/miembros/*'), 0, 12), 'reason' => 'grouped', 'source' => 'environment'],
            ))
            ->once();
    }

    public function test_a_stored_heatmap_page_that_became_unsafe_is_left_out_too(): void
    {
        $this->enableAnalytics();
        app(AnalyticsSettingsServiceInterface::class)->save(new AnalyticsSettingsDTO(enabled: true, heatmapPaths: ['/foro']));
        config(['analytics.heatmap_paths' => null]);
        Route::get('/foro/{id}', static fn (): string => 'x');
        app(SettingsServiceInterface::class)->set(AnalyticsSettingsServiceInterface::HEATMAP_PATHS_KEY, "/foro/*\n/");
        $this->app->forgetScopedInstances();

        $this->assertSame(['/'], $this->paths());
    }

    public function test_an_incomplete_installation_is_reported_once_a_day(): void
    {
        $log = Log::spy();
        $this->installAnalytics(['analytics.website_id' => 'not-a-uuid']);
        $provider = new AnalyticsServiceProvider($this->app);

        $provider->boot($this->configuration());
        $provider->boot($this->configuration());

        $log->shouldHaveReceived('warning')->with('A UMAMI_* setting is missing or invalid; usage analytics is off.', [])->once();
    }

    public function test_no_heatmap_page_while_off(): void
    {
        $this->installAnalytics(['analytics.heatmap_paths' => '/']);

        $this->assertSame([], $this->paths());
    }

    public function test_unreadable_settings_count_as_off(): void
    {
        $this->installAnalytics();
        $this->app->instance(AnalyticsSettingsServiceInterface::class, new class implements AnalyticsSettingsServiceInterface
        {
            public function current(): AnalyticsSettingsDTO
            {
                throw new RuntimeException('settings unreadable');
            }

            public function save(AnalyticsSettingsDTO $settings): void {}
        });

        $this->assertFalse($this->configuration()->enabled());
        $this->assertNull($this->configuration()->scriptSource(false));
        $this->assertFalse($this->configuration()->measuresPanel());
        $this->assertFalse($this->configuration()->capturesErrors(false));
        $this->assertFalse($this->configuration()->capturesErrors(true));
    }

    public function test_browser_errors_are_on_by_default_inside_the_global_switch(): void
    {
        $this->installAnalytics();
        $this->assertFalse($this->configuration()->capturesErrors(false));
        $this->assertFalse($this->configuration()->capturesErrors(true));

        $this->enableAnalytics();
        $this->assertTrue($this->configuration()->capturesErrors(false));
        $this->assertTrue($this->configuration()->capturesErrors(true));
    }

    public function test_browser_errors_have_their_own_switch(): void
    {
        $this->enableAnalytics();
        app(AnalyticsSettingsServiceInterface::class)->save(new AnalyticsSettingsDTO(enabled: true, captureErrors: false));

        $this->assertFalse($this->configuration()->capturesErrors(false));
        $this->assertFalse($this->configuration()->capturesErrors(true));
        $this->assertTrue($this->configuration()->enabled());
    }

    public function test_the_panel_reports_errors_only_while_it_is_measured(): void
    {
        $this->enableAnalytics(measurePanel: false);
        $this->assertTrue($this->configuration()->capturesErrors(false));
        $this->assertFalse($this->configuration()->capturesErrors(true));

        $this->enableAnalytics(['analytics.panel_website_id' => null]);
        $this->assertFalse($this->configuration()->capturesErrors(true));
    }

    /**
     * @return list<string>
     */
    private function paths(): array
    {
        return array_map(
            static fn (AnalyticsPathPattern $pattern): string => $pattern->toString(),
            $this->configuration()->heatmapPaths(),
        );
    }
}
