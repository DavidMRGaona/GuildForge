<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\Support\Analytics\EnablesAnalytics;
use Tests\TestCase;

final class AnalyticsStatusCommandTest extends TestCase
{
    use EnablesAnalytics;
    use LazilyRefreshDatabase;

    public function test_it_exits_with_one_without_an_installation(): void
    {
        config(['analytics.script_url' => null, 'analytics.website_id' => null]);

        $this->artisanCommand('analytics:status')->assertExitCode(1);
    }

    public function test_it_exits_with_one_when_a_value_is_invalid(): void
    {
        $this->enableAnalytics(['analytics.script_url' => 'http://umami.example.org/script.js']);

        $this->artisanCommand('analytics:status')
            ->expectsOutputToContain('missing or invalid')
            ->assertExitCode(1);
    }

    public function test_it_exits_with_one_while_switched_off(): void
    {
        $this->installAnalytics();

        $this->artisanCommand('analytics:status')
            ->expectsOutputToContain('switched off')
            ->assertExitCode(1);
    }

    public function test_it_exits_with_zero_while_on_and_never_prints_the_websites(): void
    {
        $this->enableAnalytics();

        $this->artisanCommand('analytics:status')
            ->expectsOutputToContain('on')
            ->doesntExpectOutputToContain(self::ANALYTICS_WEBSITE_ID)
            ->assertExitCode(0);
    }
}
