<?php

declare(strict_types=1);

namespace Tests\Feature\Analytics;

use App\Application\Analytics\DTOs\AnalyticsSettingsDTO;
use App\Application\Analytics\Services\AnalyticsSettingsServiceInterface;
use App\Application\Impersonation\Services\ImpersonationServiceInterface;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Filament\Pages\SiteSettings;
use App\Filament\Resources\EventResource\Pages\EditEvent;
use App\Infrastructure\Analytics\AnalyticsBrowserConfig;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Foundation\Vite as ViteFoundation;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\HtmlString;
use Tests\Support\Analytics\EnablesAnalytics;
use Tests\TestCase;

/**
 * The panel's tracker (core#942): its own website, the route's address (never a record) and the
 * Filament page as the page.
 */
final class PanelUsageAnalyticsTest extends TestCase
{
    use EnablesAnalytics;
    use LazilyRefreshDatabase;

    public function test_the_panel_loads_its_own_website_while_measured(): void
    {
        $this->enableAnalytics();
        $admin = UserModel::factory()->admin()->create();

        $html = $this->actingAs($admin)->get('/admin')->assertOk()->getContent();

        $this->assertIsString($html);
        $this->assertStringContainsString('usageAnalyticsBeforeSend', $html);
        $this->assertStringContainsString(self::ANALYTICS_PANEL_WEBSITE_ID, $html);
        $this->assertStringNotContainsString(self::ANALYTICS_WEBSITE_ID, $html);
    }

    public function test_the_panel_reports_browser_errors_only_through_the_site_rules(): void
    {
        $this->enableAnalytics();
        $admin = UserModel::factory()->admin()->create();

        $html = (string) $this->actingAs($admin)->get('/admin')->assertOk()->getContent();
        $config = $this->configOf($html);

        $this->assertTrue($config['captureErrors'] ?? null);
        // Errors only leave through the rules script; until it loads, none does
        $this->assertStringContainsString("type === 'error'", $html);
        $this->assertStringContainsString('usageAnalyticsCleanError', $html);
        $this->assertStringContainsString("'data-errors'", $html);
    }

    public function test_with_the_build_present_the_panel_gets_the_error_rules_from_the_manifest(): void
    {
        $directory = 'build-error-rules-test';
        $path = public_path($directory);
        File::ensureDirectoryExists($path);
        File::put($path.'/manifest.json', (string) json_encode([
            'resources/js/panel/usageErrors.ts' => [
                'file' => 'abc123.js',
                'src' => 'resources/js/panel/usageErrors.ts',
                'isEntry' => true,
            ],
        ]));

        try {
            // The rest of the tests run without a build: only this entry is read from the manifest
            $this->app->instance(ViteFoundation::class, new class extends ViteFoundation
            {
                public function __invoke($entrypoints, $buildDirectory = null): HtmlString
                {
                    return new HtmlString('');
                }

                public function asset($asset, $buildDirectory = null): string
                {
                    return $asset === 'resources/js/panel/usageErrors.ts' ? parent::asset($asset, $buildDirectory) : '';
                }
            });
            Vite::clearResolvedInstance(ViteFoundation::class);
            Vite::useBuildDirectory($directory);
            $this->enableAnalytics();
            $admin = UserModel::factory()->admin()->create();

            $config = $this->configOf((string) $this->actingAs($admin)->get('/admin')->assertOk()->getContent());

            $this->assertSame('/'.$directory.'/abc123.js', parse_url((string) ($config['errorFilterUrl'] ?? ''), PHP_URL_PATH));
        } finally {
            File::deleteDirectory($path);
        }
    }

    public function test_the_panel_asks_for_no_error_capture_with_the_setting_off(): void
    {
        $this->enableAnalytics();
        app(AnalyticsSettingsServiceInterface::class)->save(new AnalyticsSettingsDTO(enabled: true, measurePanel: true, captureErrors: false));
        $admin = UserModel::factory()->admin()->create();

        $config = $this->configOf((string) $this->actingAs($admin)->get('/admin')->assertOk()->getContent());

        $this->assertFalse($config['captureErrors'] ?? null);
        $this->assertNull($config['errorFilterUrl'] ?? null);
    }

    public function test_a_record_is_never_named_only_its_route(): void
    {
        $this->enableAnalytics();
        $admin = UserModel::factory()->admin()->create();
        $event = EventModel::factory()->create();

        $html = (string) $this->actingAs($admin)->get(EditEvent::getUrl(['record' => $event]))->assertOk()->getContent();

        $config = $this->configOf($html);

        $this->assertSame('/admin/events/{record}/edit', $config['url'] ?? null);
        $this->assertSame('EventResource/EditEvent', $config['page'] ?? null);
        $this->assertSame('core', $config['module'] ?? null);
        $this->assertSame('staff', $config['audience'] ?? null);
        $this->assertArrayHasKey('core.page.viewed', (array) ($config['events'] ?? []));
        $this->assertStringContainsString("umami.track('core.page.viewed'", $html);
        $this->assertStringNotContainsString($event->id, $this->analyticsScriptOf($html));
        $this->assertStringNotContainsString($event->title, $this->analyticsScriptOf($html));
    }

    public function test_nothing_while_the_panel_is_not_measured(): void
    {
        $admin = UserModel::factory()->admin()->create();

        $this->enableAnalytics(measurePanel: false);
        $this->assertStringNotContainsString('usageAnalyticsBeforeSend', (string) $this->actingAs($admin)->get('/admin')->getContent());

        $this->enableAnalytics(['analytics.panel_website_id' => null]);
        $this->assertStringNotContainsString('usageAnalyticsBeforeSend', (string) $this->actingAs($admin)->get('/admin')->getContent());

        $this->installAnalytics();
        $this->switchAnalytics(false);
        $this->assertStringNotContainsString('usageAnalyticsBeforeSend', (string) $this->actingAs($admin)->get('/admin')->getContent());
    }

    public function test_nothing_when_the_browser_asks_not_to_be_tracked(): void
    {
        $this->enableAnalytics();
        $admin = UserModel::factory()->admin()->create();

        $html = (string) $this->actingAs($admin)->get('/admin', ['Sec-GPC' => '1'])->getContent();

        $this->assertStringNotContainsString('usageAnalyticsBeforeSend', $html);
    }

    public function test_nothing_while_impersonating(): void
    {
        $this->enableAnalytics();
        $admin = UserModel::factory()->admin()->create();
        $editor = UserModel::factory()->editor()->create();
        $this->actingAs($admin);
        $this->app->make(ImpersonationServiceInterface::class)->start($admin, $editor, ImpersonationMode::ReadOnly);

        $html = (string) $this->get('/admin')->getContent();

        $this->assertStringNotContainsString('usageAnalyticsBeforeSend', $html);
    }

    public function test_panel_pages_have_stable_names(): void
    {
        $this->assertSame('EventResource/EditEvent', AnalyticsBrowserConfig::panelPageName(EditEvent::class));
        $this->assertSame('SiteSettings', AnalyticsBrowserConfig::panelPageName(SiteSettings::class));
        $this->assertSame(
            'GameTableResource/ListGameTables',
            AnalyticsBrowserConfig::panelPageName('Modules\\GameTables\\Filament\\Resources\\GameTableResource\\Pages\\ListGameTables'),
        );
    }

    /**
     * The settings the panel's script was given (Blade's `@js()` writes them as `JSON.parse('…')`).
     *
     * @return array<string, mixed>
     */
    private function configOf(string $html): array
    {
        $this->assertSame(1, preg_match("/const config = JSON\\.parse\\('(.*?)'\\);/", $html, $matches));
        // The JavaScript string uses JSON's escapes, so JSON reads it back
        $json = json_decode('"'.$matches[1].'"');
        $this->assertIsString($json);
        $config = json_decode($json, true);
        $this->assertIsArray($config);

        return $config;
    }

    private function analyticsScriptOf(string $html): string
    {
        $start = strpos($html, 'usageAnalyticsBeforeSend');
        $this->assertNotFalse($start);

        return substr($html, max(0, $start - 600), 3000);
    }
}
