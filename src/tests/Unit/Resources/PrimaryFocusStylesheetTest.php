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
     * @return array<string, string>
     */
    private function declarationsOf(string $selector): array
    {
        $css = (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(dirname(__DIR__, 3).'/resources/css/app.css'));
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
}
