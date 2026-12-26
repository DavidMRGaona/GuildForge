<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Moderation;

use App\Domain\Moderation\Exceptions\InvalidDecisionReasonException;
use App\Domain\Moderation\ValueObjects\DecisionReason;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DecisionReasonTest extends TestCase
{
    public function test_it_keeps_what_was_written_without_the_blanks_around(): void
    {
        $this->assertSame("Es publicidad.\nOtra vez 👩‍👧", DecisionReason::fromInput("  Es publicidad.\r\nOtra vez 👩‍👧 \n")->text);
    }

    public function test_direction_and_control_marks_go(): void
    {
        $this->assertSame('Es spam', DecisionReason::fromInput("Es \u{202E}spam\u{0007}")->text);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function blanks(): iterable
    {
        yield 'nothing' => [''];
        yield 'spaces' => [" \n\t "];
        yield 'no-break spaces' => ["\u{00A0}\u{3000}"];
        yield 'zero width' => ["\u{200B}\u{200D}\u{FEFF}"];
        yield 'blank letters' => ["\u{3164}\u{2800}"];
        yield 'not UTF-8' => ["\xC3\x28"];
    }

    #[DataProvider('blanks')]
    public function test_a_reason_nobody_could_read_is_refused(string $input): void
    {
        $this->expectException(InvalidDecisionReasonException::class);

        DecisionReason::fromInput($input);
    }

    public function test_it_is_never_cut_but_refused_when_too_long(): void
    {
        $this->assertSame(DecisionReason::MAX_LENGTH, mb_strlen(DecisionReason::fromInput(str_repeat('ñ', DecisionReason::MAX_LENGTH))->text));

        $this->expectException(InvalidDecisionReasonException::class);

        DecisionReason::fromInput(str_repeat('ñ', DecisionReason::MAX_LENGTH + 1));
    }
}
