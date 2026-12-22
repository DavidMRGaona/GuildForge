<?php

declare(strict_types=1);

namespace Tests\Unit\Resources;

use App\Domain\ValueObjects\HexColor;
use App\Domain\ValueObjects\NeutralPalette;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The example texts of the panel's fields and the dash of an empty cell reach WCAG AA on the
 * surfaces they are drawn on, in both schemes (core#1100).
 */
final class PanelExampleTextContrastTest extends TestCase
{
    /** A field of the dark panel: 5 % of white over a gray-900 surface. */
    private const string DARK_FIELD = '#33312F';

    /**
     * @return array<string, array{string}>
     */
    public static function exampleTexts(): array
    {
        return [
            'fields' => ['::placeholder'],
            'selects' => ['.fi-select-input-placeholder'],
            'table selects' => ['.fi-fo-modal-table-select-placeholder'],
            'markdown editor' => ['.fi-fo-markdown-editor-placeholder'],
            'rich editor' => ['.tiptap p.is-editor-empty:first-child::before'],
            'empty cells' => ['.fi-ta-placeholder'],
            'empty entries' => ['.fi-in-placeholder'],
        ];
    }

    #[DataProvider('exampleTexts')]
    public function test_it_reads_in_the_light_scheme(string $element): void
    {
        $this->assertReads(".fi {$element}", ['#FFFFFF', NeutralPalette::SHADES[50]]);
    }

    #[DataProvider('exampleTexts')]
    public function test_it_reads_in_the_dark_scheme(string $element): void
    {
        $this->assertReads(".fi.dark {$element}", [self::DARK_FIELD, NeutralPalette::SHADES[900]]);
    }

    /**
     * @param  list<string>  $surfaces
     */
    private function assertReads(string $selector, array $surfaces): void
    {
        $colour = new HexColor(NeutralPalette::SHADES[$this->shadeOf($selector)]);

        foreach ($surfaces as $surface) {
            $this->assertGreaterThanOrEqual(4.5, $colour->contrastRatio(new HexColor($surface)), "{$selector} on {$surface}");
        }
    }

    private function shadeOf(string $selector): int
    {
        $css = (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(dirname(__DIR__, 3).'/resources/css/filament/admin/theme.css'));
        $found = preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $blocks, PREG_SET_ORDER);
        $this->assertNotFalse($found);

        foreach ($blocks as $block) {
            if (in_array($selector, array_map(trim(...), explode(',', $block[1])), true)
                && preg_match('/(?<![-\w])color:\s*var\(--gray-(\d+)\)/', $block[2], $shade) === 1) {
                return (int) $shade[1];
            }
        }

        $this->fail("The panel theme gives {$selector} no grey");
    }
}
