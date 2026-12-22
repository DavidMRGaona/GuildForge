<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Domain\ValueObjects\HexColor;
use App\Filament\Pages\SiteSettings;
use App\Filament\View\ReadableButtonComponent;
use Filament\Support\Colors\Color;
use Filament\Support\Facades\FilamentColor;
use Filament\Support\View\Components\ButtonComponent;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClassConstant;
use Tests\TestCase;

/**
 * The label of the panel's filled buttons reaches WCAG AA whatever the site's colour, in both schemes
 * and under the pointer (core#1100).
 */
final class ReadableButtonsTest extends TestCase
{
    private const array PAIRS = [
        'bg' => 'text',
        'hover:bg' => 'hover:text',
        'dark:bg' => 'dark:text',
        'dark:hover:bg' => 'dark:hover:text',
    ];

    /**
     * @return array<string, array{string}>
     */
    public static function siteColours(): array
    {
        $colours = [
            'a pale yellow' => ['#FDE047'],
            'a mid green' => ['#32B165'],
            'a pale blue' => ['#76AAED'],
            'a mid orange' => ['#EA580C'],
            'a mid grey' => ['#808080'],
            'almost black' => ['#111111'],
            'white' => ['#FFFFFF'],
        ];

        /** @var array<string, array{primary: string, accent: string}> $presets */
        $presets = (new ReflectionClassConstant(SiteSettings::class, 'THEME_PRESETS'))->getValue();

        foreach ($presets as $name => $preset) {
            $colours[$name] = [$preset['primary']];
            $colours["{$name} accent"] = [$preset['accent']];
        }

        return $colours;
    }

    #[DataProvider('siteColours')]
    public function test_the_label_reads_on_every_background(string $hex): void
    {
        $this->assertLabelReads(Color::generateV3Palette($hex));
    }

    public function test_the_label_reads_with_the_other_colours_of_the_panel(): void
    {
        foreach (['danger', 'success', 'warning', 'info'] as $name) {
            /** @var array<int, string>|null $palette */
            $palette = FilamentColor::getColor($name);
            $this->assertNotNull($palette);
            $this->assertLabelReads($palette, $name);
        }
    }

    public function test_the_default_colour_only_changes_its_dark_background(): void
    {
        $palette = Color::generateV3Palette('#D97706');

        $this->assertSame(
            ['bg' => 400, 'hover:bg' => 300, 'dark:bg' => 700, 'dark:hover:bg' => 800, 'text' => 950, 'hover:text' => 800, 'dark:text' => 0, 'dark:hover:text' => 0],
            $this->button()->getColorMap($palette),
        );
    }

    public function test_a_colour_that_already_reads_keeps_the_shades_of_filament(): void
    {
        $palette = Color::generateV3Palette('#9333EA');

        $this->assertSame((new ButtonComponent)->getColorMap($palette), $this->button()->getColorMap($palette));
    }

    public function test_an_outlined_button_is_left_as_it_is(): void
    {
        $palette = Color::generateV3Palette('#D97706');

        $this->assertSame(
            (new ButtonComponent(isOutlined: true))->getColorMap($palette),
            ButtonComponent::make(isOutlined: true)->getColorMap($palette),
        );
    }

    /**
     * @param  array<int, string>  $palette
     */
    private function assertLabelReads(array $palette, string $colour = ''): void
    {
        $map = $this->button()->getColorMap($palette);

        foreach (self::PAIRS as $background => $text) {
            $label = $map[$text] === 0 ? '#FFFFFF' : Color::convertToHex($palette[$map[$text]]);
            $ratio = (new HexColor(Color::convertToHex($palette[$map[$background]])))->contrastRatio(new HexColor($label));

            $this->assertGreaterThanOrEqual(4.5, $ratio, trim("{$colour} {$background}"));
        }

        // The label never swaps between light and dark under the pointer
        $this->assertSame($map['text'] <= 50, $map['hover:text'] <= 50, trim("{$colour} label"));
        $this->assertSame($map['dark:text'] <= 50, $map['dark:hover:text'] <= 50, trim("{$colour} dark label"));
        $this->assertNotSame($map['bg'], $map['hover:bg'], trim("{$colour} hover"));
        $this->assertNotSame($map['dark:bg'], $map['dark:hover:bg'], trim("{$colour} dark hover"));
    }

    private function button(): ButtonComponent
    {
        $button = ButtonComponent::make();
        $this->assertInstanceOf(ReadableButtonComponent::class, $button);

        return $button;
    }
}
