<?php

declare(strict_types=1);

namespace Tests\Unit\Resources;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `primary` alone is no theme colour, so Tailwind writes no `focus:ring-primary` and the like, in the core's
 * sheet nor in a module's: a focus ring without its colour takes the text's, black or white (core#1185).
 * app.css writes them by hand, and every module page loads it.
 */
final class PrimaryFocusStylesheetTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function utilities(): iterable
    {
        foreach (['focus', 'focus-visible'] as $state) {
            yield "{$state}:ring-primary" => [".{$state}\\:ring-primary:{$state}", '--tw-ring-color'];
            yield "{$state}:border-primary" => [".{$state}\\:border-primary:{$state}", 'border-color'];
            yield "{$state}:outline-primary" => [".{$state}\\:outline-primary:{$state}", 'outline-color'];
        }

        // Without a state, and under the pointer (core#1195)
        yield 'ring-primary' => ['.ring-primary', '--tw-ring-color'];
        yield 'hover:border-primary' => ['.hover\\:border-primary:hover', 'border-color'];
    }

    #[DataProvider('utilities')]
    public function test_the_primary_colour_is_written_by_hand(string $selector, string $property): void
    {
        $this->assertSame([$property => 'var(--color-primary)'], $this->declarationsOf($selector));
    }

    public function test_the_border_without_a_state_keeps_its_colour(): void
    {
        $this->assertSame(['border-color' => 'var(--color-primary)'], $this->declarationsOf('.border-primary'));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function hovers(): iterable
    {
        $link = 'var(--color-primary-link, var(--color-primary))';

        yield 'hover:text-primary' => ['.hover\\:text-primary:hover', 'color', $link];
        yield 'group-hover:text-primary' => ['.group:hover .group-hover\\:text-primary', 'color', $link];
        yield 'the links of a footer text' => ['.\\[\\&_a\\:hover\\]\\:text-primary a:hover', 'color', $link];
        yield 'hover:bg-primary-light' => ['.hover\\:bg-primary-light:hover', 'background-color', 'var(--color-primary-light)'];
    }

    /**
     * In a layer they would lose to the colour at rest in the sheet of a module, which has no layers.
     */
    #[DataProvider('hovers')]
    public function test_a_hover_is_written_outside_any_layer(string $selector, string $property, string $value): void
    {
        $css = $this->stylesheet();
        $layer = strpos($css, '@layer utilities');
        $this->assertIsInt($layer);

        $this->assertSame([$property => $value], $this->declarationsOf($selector));
        $this->assertGreaterThan($this->endOfBlock($css, $layer), strpos($css, $selector));
    }

    /**
     * The footer is dark in both schemes, and the light one's link colour is made for light backgrounds.
     */
    public function test_the_footer_takes_a_light_link_colour_in_the_light_scheme(): void
    {
        $this->assertSame(
            ['--color-primary-link' => 'var(--color-primary-300, #fcd34d)'],
            $this->declarationsOf(':root:not(.dark) .site-footer'),
        );
        $this->assertSame(
            2,
            substr_count((string) file_get_contents(dirname(__DIR__, 3).'/resources/js/components/layout/TheFooter.vue'), 'class="site-footer bg-neutral-800 dark:bg-neutral-900"'),
        );
    }

    /**
     * @return array<string, string>
     */
    private function declarationsOf(string $selector): array
    {
        $css = $this->stylesheet();
        $declarations = [];

        preg_match_all('/([^{};]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER);

        foreach ($rules as [, $selectors, $body]) {
            if (! in_array($selector, array_map(trim(...), explode(',', $selectors)), true)) {
                continue;
            }

            foreach (array_filter(array_map(trim(...), explode(';', $body))) as $declaration) {
                [$property, $value] = array_map(trim(...), explode(':', $declaration, 2));
                $declarations[$property] = $value;
            }
        }

        return $declarations;
    }

    private function stylesheet(): string
    {
        return (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(dirname(__DIR__, 3).'/resources/css/app.css'));
    }

    private function endOfBlock(string $css, int $start): int
    {
        $depth = 0;

        for ($at = (int) strpos($css, '{', $start); $at < strlen($css); $at++) {
            $depth += match ($css[$at]) {
                '{' => 1,
                '}' => -1,
                default => 0,
            };

            if ($depth === 0) {
                return $at;
            }
        }

        $this->fail('The block never ends');
    }
}
