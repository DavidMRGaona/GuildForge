<?php

declare(strict_types=1);

namespace Tests\Feature\Analytics;

use App\Application\Analytics\DTOs\AnalyticsSettingsDTO;
use App\Application\Analytics\Services\AnalyticsConfigurationInterface;
use App\Application\Analytics\Services\AnalyticsSettingsServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Infrastructure\Analytics\AnalyticsExclusions;
use App\Infrastructure\Analytics\AnalyticsSettingsService;
use Illuminate\Support\Facades\Route;
use Mockery;
use Tests\TestCase;

/**
 * Usage analytics is asked by the security policy, the shared prop and the panel on every page
 * (core#942): its settings are read once per request and the browser's list once per process.
 */
final class AnalyticsReadsOncePerRequestTest extends TestCase
{
    public function test_the_settings_are_read_once_and_again_after_saving(): void
    {
        $stored = Mockery::mock(SettingsServiceInterface::class);
        // Nine settings each time they are read (twice: once, and again after saving), and the five data of the tool compared before they are written
        $stored->shouldReceive('get')->times(9 + 5 + 9)->andReturn(null);
        $stored->shouldReceive('set');
        $service = new AnalyticsSettingsService($stored);

        $service->current();
        $service->current();
        $service->save(new AnalyticsSettingsDTO(enabled: true));
        $service->current();

        $this->assertFalse($service->current()->enabled);
    }

    public function test_the_configuration_and_its_settings_live_for_the_request(): void
    {
        $this->assertSame(app(AnalyticsSettingsServiceInterface::class), app(AnalyticsSettingsServiceInterface::class));
        $this->assertSame(app(AnalyticsConfigurationInterface::class), app(AnalyticsConfigurationInterface::class));

        $first = app(AnalyticsSettingsServiceInterface::class);
        $this->app->forgetScopedInstances();

        $this->assertNotSame($first, app(AnalyticsSettingsServiceInterface::class));
    }

    public function test_the_browser_list_is_worked_out_once_and_follows_a_new_route(): void
    {
        $exclusions = app(AnalyticsExclusions::class);
        $first = $exclusions->browserPatterns();

        $this->assertSame($first, app(AnalyticsExclusions::class)->browserPatterns());

        Route::get('/avisos-nuevos/{token}', static fn (): string => 'x')->name('site-notifications.example');

        $this->assertContains('/avisos-nuevos/*', app(AnalyticsExclusions::class)->browserPatterns());
    }
}
