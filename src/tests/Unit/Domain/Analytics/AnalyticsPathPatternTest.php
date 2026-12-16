<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Analytics;

use App\Domain\Analytics\ValueObjects\AnalyticsPathPattern;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AnalyticsPathPatternTest extends TestCase
{
    public function test_an_exact_path_matches_only_itself(): void
    {
        $pattern = AnalyticsPathPattern::tryFrom('/eventos');

        $this->assertNotNull($pattern);
        $this->assertTrue($pattern->matches('/eventos'));
        $this->assertTrue($pattern->matches('/eventos/'));
        $this->assertFalse($pattern->matches('/eventos/torneo'));
        $this->assertFalse($pattern->matches('/eventoss'));
    }

    public function test_a_prefix_matches_what_is_below_it_but_not_itself(): void
    {
        $pattern = AnalyticsPathPattern::tryFrom('/eventos/*');

        $this->assertNotNull($pattern);
        $this->assertTrue($pattern->matches('/eventos/torneo'));
        $this->assertTrue($pattern->matches('/eventos/torneo/fotos'));
        $this->assertFalse($pattern->matches('/eventos'));
        $this->assertFalse($pattern->matches('/eventoss/torneo'));
    }

    public function test_the_home_page_is_an_exact_path(): void
    {
        $pattern = AnalyticsPathPattern::tryFrom('/');

        $this->assertNotNull($pattern);
        $this->assertTrue($pattern->matches('/'));
        $this->assertFalse($pattern->matches('/eventos'));
    }

    public function test_it_is_written_back_as_given_without_blanks_or_a_trailing_slash(): void
    {
        $this->assertSame('/eventos', AnalyticsPathPattern::tryFrom('  /eventos/ ')?->toString());
        $this->assertSame('/eventos/*', AnalyticsPathPattern::tryFrom('/eventos/*')?->toString());
        $this->assertSame('/', AnalyticsPathPattern::tryFrom('/')?->toString());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidPatterns(): array
    {
        return [
            'empty' => [''],
            'relative' => ['eventos'],
            'absolute url' => ['https://example.org/eventos'],
            'protocol relative' => ['//example.org'],
            'query' => ['/eventos?page=2'],
            'fragment' => ['/eventos#top'],
            'wildcard in the middle' => ['/eventos/*/fotos'],
            'parent' => ['/eventos/../perfil'],
            'backslash' => ['/eventos\\x'],
            'space' => ['/mis eventos'],
            'too long' => ['/'.str_repeat('a', AnalyticsPathPattern::MAX_LENGTH)],
        ];
    }

    #[DataProvider('invalidPatterns')]
    public function test_it_refuses_anything_but_a_plain_path(string $value): void
    {
        $this->assertNull(AnalyticsPathPattern::tryFrom($value));
    }

    public function test_a_list_is_read_from_commas_or_lines_dropping_invalid_and_repeated_entries(): void
    {
        $patterns = AnalyticsPathPattern::listFrom("/, /eventos\n/eventos/*\r\nmal\n/eventos\n\n");

        $this->assertSame(['/', '/eventos', '/eventos/*'], array_map(
            static fn (AnalyticsPathPattern $pattern): string => $pattern->toString(),
            $patterns,
        ));
    }

    public function test_a_list_keeps_at_most_the_limit(): void
    {
        $value = implode(',', array_map(static fn (int $i): string => '/p'.$i, range(1, AnalyticsPathPattern::MAX_ITEMS + 5)));

        $this->assertCount(AnalyticsPathPattern::MAX_ITEMS, AnalyticsPathPattern::listFrom($value));
    }

    public function test_any_of_a_list_matches(): void
    {
        $patterns = AnalyticsPathPattern::listFrom('/,/foro/*');

        $this->assertTrue(AnalyticsPathPattern::anyMatches($patterns, '/foro/reglas'));
        $this->assertTrue(AnalyticsPathPattern::anyMatches($patterns, '/'));
        $this->assertFalse(AnalyticsPathPattern::anyMatches($patterns, '/foro'));
    }
}
