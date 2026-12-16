<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Analytics;

use App\Infrastructure\Analytics\AnalyticsSearchTerm;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AnalyticsSearchTermTest extends TestCase
{
    public function test_a_term_is_normalized_like_a_search_without_results(): void
    {
        $this->assertSame('torneo de dragones', AnalyticsSearchTerm::from("  Torneo   DE\tDragones "));
    }

    public function test_a_term_is_cut_to_fifty_characters(): void
    {
        $term = AnalyticsSearchTerm::from(str_repeat('dragon ', 20));

        $this->assertNotNull($term);
        $this->assertLessThanOrEqual(AnalyticsSearchTerm::MAX_LENGTH, mb_strlen($term));
        $this->assertSame(trim($term), $term);
    }

    #[DataProvider('refused')]
    public function test_a_term_that_looks_like_personal_data_is_never_kept(string $query): void
    {
        $this->assertNull(AnalyticsSearchTerm::from($query));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function refused(): array
    {
        return [
            'an email' => ['ana@example.org'],
            'an email among words' => ['escribir a ana@example.org ya'],
            'a phone number' => ['600 123 456 7'],
            'many digits' => ['1234567'],
            'too short' => ['a'],
            'empty' => ['   '],
        ];
    }

    public function test_the_rule_holds_for_digits_beyond_the_cut(): void
    {
        // The digits sit past the 50th character: the rule is applied to the whole query first
        $this->assertNull(AnalyticsSearchTerm::from(str_repeat('a', 60).' 1234567'));
    }

    public function test_a_few_digits_are_fine(): void
    {
        $this->assertSame('warhammer 40000', AnalyticsSearchTerm::from('Warhammer 40000'));
    }
}
