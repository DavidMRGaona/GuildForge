<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Rules;

use App\Domain\ValueObjects\HexColor;
use App\Http\Rules\HexColourFormat;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class HexColourFormatTest extends TestCase
{
    #[DataProvider('values')]
    public function test_it_takes_only_hash_and_three_or_six_digits(mixed $value, bool $valid): void
    {
        $this->assertSame($valid, Validator::make(['colour' => $value], ['colour' => new HexColourFormat])->passes());

        // Whatever it takes, the theme can read
        if ($valid && is_string($value)) {
            $this->assertInstanceOf(HexColor::class, HexColor::tryFrom($value));
        }
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function values(): iterable
    {
        yield 'six digits' => ['#D97706', true];
        yield 'lower case' => ['#d97706', true];
        yield 'three digits' => ['#F60', true];
        yield 'a name' => ['teal', false];
        yield 'no hash' => ['D97706', false];
        yield 'four digits' => ['#F608', false];
        yield 'eight digits' => ['#D9770680', false];
        yield 'not hexadecimal' => ['#GGGGGG', false];
        yield 'a line after it' => ["#D97706\n", false];
        yield 'rgb()' => ['rgb(1, 2, 3)', false];
        yield 'a list' => [['#D97706'], false];
    }
}
