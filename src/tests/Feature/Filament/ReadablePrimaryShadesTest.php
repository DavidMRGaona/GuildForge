<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Domain\ValueObjects\HexColor;
use App\Filament\View\ReadablePrimaryShades;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Support\Colors\Color;
use Filament\Support\Colors\ColorManager;
use Filament\Support\Facades\FilamentColor;
use Filament\Support\View\Components\ToggleComponent;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use Tests\TestCase;

/**
 * The shades Filament writes text and focus rings with reach WCAG AA whatever the site's colour, in both
 * schemes (core#1118).
 */
final class ReadablePrimaryShadesTest extends TestCase
{
    use LazilyRefreshDatabase;

    /** The page, a surface, the marked entry of a menu or a tab, an elevated surface and the current page of a paginator. */
    private const array DARK_BACKGROUNDS = ['#181818', '#282624', '#33312F', '#303030', '#3E3C3A'];

    private const array LIGHT_BACKGROUNDS = ['#FFFFFF', '#FAFAF9', '#F5F5F4'];

    #[DataProviderExternal(ReadableButtonsTest::class, 'siteColours')]
    public function test_text_and_focus_rings_read_in_both_schemes(string $hex): void
    {
        $palette = $this->useColour($hex);

        foreach ([600, 700] as $shade) {
            $this->assertContrast(4.5, $this->shade(':root:not(.dark)', $shade, $palette), self::LIGHT_BACKGROUNDS, "{$hex} {$shade}, light");
        }

        $this->assertContrast(4.5, $this->shade(':root.dark', 400, $palette), self::DARK_BACKGROUNDS, "{$hex} 400, dark");

        $marks = $this->shade(':root.dark', 500, $palette);
        $this->assertContrast(4.5, $marks, ['#181818', '#282624'], "{$hex} 500 as text, dark");
        $this->assertContrast(3.0, $marks, self::DARK_BACKGROUNDS, "{$hex} 500 as a ring, dark");
    }

    public function test_the_white_mark_of_a_checkbox_still_reads_on_a_lightened_shade(): void
    {
        foreach (['#DC2626', '#9333EA', '#475569', '#0F766E', '#111111'] as $hex) {
            $this->assertContrast(3.0, $this->shade(':root.dark', 500, $this->useColour($hex)), ['#FFFFFF'], $hex);
        }
    }

    public function test_filled_buttons_and_toggles_keep_the_palette(): void
    {
        $palette = $this->useColour('#475569');
        $style = ReadablePrimaryShades::style();

        $this->assertStringContainsString(":root :is(.fi-btn:not(.fi-outlined),.fi-toggle).fi-color-primary{--color-400:{$palette[400]};--color-500:{$palette[500]};}", $style);
    }

    /**
     * The shade of a toggle is one the moved ones would make too light for its knob: only the original does.
     */
    public function test_the_knob_of_a_toggle_would_be_lost_on_a_moved_shade(): void
    {
        $palette = $this->useColour('#475569');
        $track = (new ToggleComponent)->getColorMap($palette)['dark:bg'] ?? null;

        $this->assertSame(400, $track);
        $this->assertContrast(3.0, new HexColor(Color::convertToHex($palette[400])), ['#FFFFFF'], 'the track kept');
        $this->assertLessThan(3.0, $this->shade(':root.dark', 400, $palette)->contrastRatio(new HexColor('#FFFFFF')));
    }

    public function test_the_default_colour_only_changes_its_light_links(): void
    {
        $palette = $this->useColour('#D97706');
        $style = ReadablePrimaryShades::style();

        $this->assertSame(1, preg_match('/^<style>:root:not\(\.dark\)\{--primary-600:#[0-9A-F]{6};\}:root :is\(\.fi-btn:not\(\.fi-outlined\),\.fi-toggle\)\.fi-color-primary\{--color-600:([^;]+);\}<\/style>$/', $style, $matches), $style);
        $this->assertSame($palette[600], $matches[1]);
    }

    public function test_a_colour_whose_shades_all_read_writes_nothing(): void
    {
        FilamentColor::register(['primary' => [400 => '#F5F5F4', 500 => '#D6D3D1', 600 => '#3B3B3B', 700 => '#282624']]);

        $this->assertSame('', ReadablePrimaryShades::style());
    }

    public function test_every_panel_page_carries_them(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create())
            ->get('/admin')
            ->assertOk()
            ->assertSee(':root:not(.dark){--primary-600:', false);
    }

    /**
     * @return array<int, string>
     */
    private function useColour(string $hex): array
    {
        $palette = Color::generateV3Palette($hex);
        // Filament keeps the first colours it is asked for
        FilamentColor::clearResolvedInstances();
        $this->app->forgetInstance(ColorManager::class);
        FilamentColor::register(['primary' => $palette]);

        return $palette;
    }

    /**
     * The colour a page ends up with: the one written for the scheme, or the palette's.
     *
     * @param  array<int, string>  $palette
     */
    private function shade(string $scheme, int $shade, array $palette): HexColor
    {
        $rule = '/'.preg_quote($scheme, '/').'\{[^}]*--primary-'.$shade.':([^;]+);/';

        return new HexColor(Color::convertToHex(preg_match($rule, ReadablePrimaryShades::style(), $matches) === 1 ? $matches[1] : $palette[$shade]));
    }

    /**
     * @param  list<string>  $backgrounds
     */
    private function assertContrast(float $minimum, HexColor $colour, array $backgrounds, string $what): void
    {
        foreach ($backgrounds as $background) {
            $this->assertGreaterThanOrEqual($minimum, round($colour->contrastRatio(new HexColor($background)), 3), "{$what} on {$background}");
        }
    }
}
