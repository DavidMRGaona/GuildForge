<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Rules;

use App\Domain\Text\ParticipantInformation;
use App\Http\Rules\ParticipantInformationLength;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

final class ParticipantInformationLengthTest extends TestCase
{
    public function test_accepts_the_maximum_counted_in_code_points(): void
    {
        $this->assertTrue($this->passes(str_repeat('ñ', ParticipantInformation::MAX_LENGTH)));
        $this->assertTrue($this->passes(str_repeat('😀', ParticipantInformation::MAX_LENGTH)));
    }

    public function test_refuses_one_character_more_with_the_max_message(): void
    {
        $validator = Validator::make(
            ['info' => str_repeat('a', ParticipantInformation::MAX_LENGTH + 1)],
            ['info' => ParticipantInformationLength::rules()],
            [],
            ['info' => 'información'],
        );

        $this->assertTrue($validator->fails());
        $this->assertSame(
            __('validation.max.string', ['attribute' => 'información', 'max' => ParticipantInformation::MAX_LENGTH]),
            $validator->errors()->first('info'),
        );
    }

    public function test_a_line_break_sent_by_the_browser_counts_once(): void
    {
        $text = str_repeat("a\r\n", intdiv(ParticipantInformation::MAX_LENGTH, 2));

        $this->assertTrue($this->passes($text));
    }

    public function test_the_field_may_be_left_empty(): void
    {
        $this->assertTrue($this->passes(null));
        $this->assertTrue($this->passes(''));
    }

    public function test_refuses_what_is_not_text(): void
    {
        $this->assertFalse($this->passes(['a']));
    }

    private function passes(mixed $value): bool
    {
        return Validator::make(['info' => $value], ['info' => ParticipantInformationLength::rules()])->passes();
    }
}
