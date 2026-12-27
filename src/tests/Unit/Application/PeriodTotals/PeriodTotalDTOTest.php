<?php

declare(strict_types=1);

namespace Tests\Unit\Application\PeriodTotals;

use App\Application\PeriodTotals\DTOs\PeriodTotalDTO;
use App\Domain\PeriodTotals\Exceptions\InvalidPeriodTotalException;
use App\Domain\PeriodTotals\PeriodTotalRule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PeriodTotalDTOTest extends TestCase
{
    public function test_it_is_a_key_a_name_and_a_count(): void
    {
        $total = new PeriodTotalDTO('new_discussions', ' Conversaciones nuevas ', 0);

        $this->assertEquals(
            ['key' => 'new_discussions', 'label' => 'Conversaciones nuevas', 'count' => 0],
            get_object_vars($total),
            'Nothing else may travel with a figure: no id, title, date or free text.',
        );
    }

    public function test_its_name_is_one_short_line_of_plain_text(): void
    {
        $total = new PeriodTotalDTO('posts', "Mensajes\n\u{202E}".str_repeat('a', 200), 1);

        $this->assertSame('Mensajes '.str_repeat('a', 110).'…', $total->label);
        $this->assertJson(json_encode($total, JSON_THROW_ON_ERROR));
    }

    /**
     * @return iterable<string, array{string, string, int, PeriodTotalRule}>
     */
    public static function brokenTotals(): iterable
    {
        yield 'an empty key' => ['', 'Mensajes', 1, PeriodTotalRule::InvalidKey];
        yield 'a key in capitals' => ['Posts', 'Mensajes', 1, PeriodTotalRule::InvalidKey];
        yield 'a key in kebab-case' => ['new-posts', 'Mensajes', 1, PeriodTotalRule::InvalidKey];
        yield 'a key that is a UUID' => ['01a24f6f-e672-7824-b992-333342ea5d39', 'Mensajes', 1, PeriodTotalRule::InvalidKey];
        yield 'a key with a trailing newline' => ["posts\n", 'Mensajes', 1, PeriodTotalRule::InvalidKey];
        yield 'a key that is too long' => [str_repeat('a', 65), 'Mensajes', 1, PeriodTotalRule::InvalidKey];
        yield 'a blank name' => ['posts', ' ', 1, PeriodTotalRule::BlankLabel];
        yield 'a name nobody can see' => ['posts', "\u{00A0}\u{200B}", 1, PeriodTotalRule::BlankLabel];
        yield 'a name that is not UTF-8' => ['posts', "Mensajes \xB1\x31", 1, PeriodTotalRule::BlankLabel];
        yield 'fewer than none' => ['posts', 'Mensajes', -1, PeriodTotalRule::NegativeCount];
    }

    #[DataProvider('brokenTotals')]
    public function test_a_total_that_breaks_a_rule_is_refused_without_repeating_it(string $key, string $label, int $count, PeriodTotalRule $rule): void
    {
        try {
            new PeriodTotalDTO($key, $label, $count);
            $this->fail('The total breaks a rule.');
        } catch (InvalidPeriodTotalException $exception) {
            $this->assertSame($rule, $exception->rule);
            $this->assertSame(sprintf('A period total breaks a rule: %s.', $rule->value), $exception->getMessage());
        }
    }
}
