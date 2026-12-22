<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Application\Services\SettingsServiceInterface;
use App\Providers\Filament\AdminPanelProvider;
use Filament\Panel;
use Filament\Support\Colors\Color;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * The panel takes the primary colour chosen in the site settings, as the site and its mails do
 * (core#1110): it read a setting nobody wrote, so it stayed in the default colour.
 */
final class PanelPrimaryColourTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_the_panel_uses_the_colour_chosen_for_the_site(): void
    {
        $this->settings()->set('theme_primary_base_color', '#0F766E');

        $this->assertSame(Color::generateV3Palette('#0F766E'), $this->primaryColour());
    }

    public function test_without_one_it_uses_the_default_colour(): void
    {
        $this->assertSame(Color::generateV3Palette('#D97706'), $this->primaryColour());
    }

    public function test_a_colour_it_cannot_read_falls_back_to_the_default_one_as_on_the_site(): void
    {
        $this->settings()->set('theme_primary_base_color', 'not a colour');

        $this->assertSame(Color::generateV3Palette('#D97706'), $this->primaryColour());
    }

    private function primaryColour(): mixed
    {
        $panel = (new AdminPanelProvider($this->app))->panel(Panel::make());

        return $panel->getColors()['primary'] ?? null;
    }

    private function settings(): SettingsServiceInterface
    {
        return $this->app->make(SettingsServiceInterface::class);
    }
}
