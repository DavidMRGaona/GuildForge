<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Association\Fees;

use App\Application\Association\Fees\DTOs\CurrentFeeDTO;
use App\Domain\Association\Fees\Exceptions\InvalidFeeException;
use App\Domain\Association\Fees\FeePeriod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CurrentFeeDTOTest extends TestCase
{
    public function test_it_keeps_what_it_was_given(): void
    {
        $fee = new CurrentFeeDTO('Cuota anual', 3000, 'EUR', FeePeriod::CalendarYear, 'Estudiante');

        $this->assertSame('Cuota anual', $fee->label);
        $this->assertSame(3000, $fee->amountCents);
        $this->assertSame('EUR', $fee->currency);
        $this->assertSame(FeePeriod::CalendarYear, $fee->period);
        $this->assertSame('Estudiante', $fee->memberType);
    }

    public function test_the_member_type_is_optional(): void
    {
        $this->assertNull((new CurrentFeeDTO('Cuota anual', 3000, 'EUR', FeePeriod::OneOff))->memberType);
    }

    public function test_a_free_fee_is_valid(): void
    {
        $this->assertSame(0, (new CurrentFeeDTO('Socio de honor', 0, 'EUR', FeePeriod::CalendarYear))->amountCents);
    }

    public function test_texts_are_trimmed_kept_on_one_line_and_cleaned_of_control_characters(): void
    {
        $fee = new CurrentFeeDTO("  Cuota\u{202E} \n anual\u{0007} ", 3000, 'EUR', FeePeriod::Monthly, "\tJubilado\u{200B} ");

        $this->assertSame('Cuota anual', $fee->label);
        $this->assertSame('Jubilado', $fee->memberType);
    }

    public function test_long_texts_are_cut(): void
    {
        $fee = new CurrentFeeDTO(str_repeat('a', 300), 3000, 'EUR', FeePeriod::Monthly, str_repeat('b', 300));

        $this->assertSame(CurrentFeeDTO::LABEL_MAX_LENGTH, mb_strlen($fee->label));
        $this->assertStringEndsWith('…', $fee->label);
        $this->assertSame(CurrentFeeDTO::MEMBER_TYPE_MAX_LENGTH, mb_strlen((string) $fee->memberType));
    }

    public function test_a_member_type_left_empty_after_cleaning_is_refused_rather_than_read_as_every_member(): void
    {
        $this->expectException(InvalidFeeException::class);

        new CurrentFeeDTO('Cuota reducida', 1500, 'EUR', FeePeriod::Monthly, " \u{200B} ");
    }

    public function test_a_member_type_that_is_not_utf8_is_refused(): void
    {
        $this->expectException(InvalidFeeException::class);

        new CurrentFeeDTO('Cuota reducida', 1500, 'EUR', FeePeriod::Monthly, "\xC3\x28");
    }

    /**
     * @return array<string, array{0: string, 1: int, 2: string}>
     */
    public static function invalidFees(): array
    {
        return [
            'empty label' => ['', 3000, 'EUR'],
            'label of blanks and controls' => [" \u{200B}\n ", 3000, 'EUR'],
            'label that is not UTF-8' => ["\xC3\x28", 3000, 'EUR'],
            'negative amount' => ['Cuota anual', -1, 'EUR'],
            'currency in lower case' => ['Cuota anual', 3000, 'eur'],
            'currency too short' => ['Cuota anual', 3000, 'EU'],
            'currency too long' => ['Cuota anual', 3000, 'EURO'],
            'currency with a symbol' => ['Cuota anual', 3000, '€'],
            'currency with a line break' => ['Cuota anual', 3000, "EUR\n"],
        ];
    }

    #[DataProvider('invalidFees')]
    public function test_an_invalid_fee_is_refused(string $label, int $amountCents, string $currency): void
    {
        $this->expectException(InvalidFeeException::class);

        new CurrentFeeDTO($label, $amountCents, $currency, FeePeriod::CalendarYear);
    }

    public function test_the_periods_are_a_closed_list(): void
    {
        $this->assertSame(
            ['calendar_year', 'academic_year', 'twelve_months', 'monthly', 'one_off'],
            $this->periodValues(),
        );
    }

    /**
     * Read through a declared type, so the check runs instead of being proven by the analyser.
     *
     * @return list<string>
     */
    private function periodValues(): array
    {
        return array_column(FeePeriod::cases(), 'value');
    }
}
