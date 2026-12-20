<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Text;

use App\Domain\Text\ParticipantInformation;
use PHPUnit\Framework\TestCase;

final class ParticipantInformationTest extends TestCase
{
    public function test_no_text_has_no_lines(): void
    {
        $this->assertSame([], ParticipantInformation::lines(null));
        $this->assertSame([], ParticipantInformation::lines(''));
        $this->assertSame([], ParticipantInformation::lines("  \n\t "));
        $this->assertSame([], ParticipantInformation::lines("\u{00A0}\u{3000}"));
        $this->assertSame([], ParticipantInformation::lines("\u{200B}\u{2060}\u{FEFF}\n\u{00A0}"));
        $this->assertSame([], ParticipantInformation::lines("\u{200E}\u{00A0}\u{202E}\u{3000}"));
    }

    public function test_lines_follow_the_rules_of_linked_plain_text(): void
    {
        $lines = ParticipantInformation::lines("Aula 3, llama al timbre.\n\nNormas: https://example.test/normas. <b>no</b> javascript:alert(1)");

        $this->assertSame([
            [['text' => 'Aula 3, llama al timbre.', 'href' => null]],
            [],
            [
                ['text' => 'Normas: ', 'href' => null],
                ['text' => 'https://example.test/normas', 'href' => 'https://example.test/normas'],
                ['text' => '. <b>no</b> javascript:alert(1)', 'href' => null],
            ],
        ], $lines);
    }

    public function test_lines_are_cut_to_the_maximum_length(): void
    {
        $lines = ParticipantInformation::lines(str_repeat('á', ParticipantInformation::MAX_LENGTH + 50));

        $this->assertSame(ParticipantInformation::MAX_LENGTH, mb_strlen($lines[0][0]['text']));
    }

    public function test_length_counts_code_points_and_a_line_break_once(): void
    {
        $this->assertSame(3, ParticipantInformation::length('ñá😀'));
        $this->assertSame(3, ParticipantInformation::length("a\r\nb"));
        $this->assertSame(3, ParticipantInformation::length("a\rb"));
    }

    public function test_is_empty_when_nothing_would_be_drawn(): void
    {
        $this->assertTrue(ParticipantInformation::isEmpty(null));
        $this->assertTrue(ParticipantInformation::isEmpty(" \u{200E}\n "));
        $this->assertFalse(ParticipantInformation::isEmpty('Trae la lista impresa'));
    }
}
