<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Support;

use App\Application\Support\OneLineText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OneLineTextTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function texts(): iterable
    {
        yield 'as it is' => ['Mensajes', 'Mensajes'];
        yield 'spaces around and repeated' => ["  Mensajes \t nuevos ", 'Mensajes nuevos'];
        yield 'several lines' => ["Mensajes\r\nnuevos\u{2028}hoy", 'Mensajes nuevos hoy'];
        yield 'only a hard space' => ["\u{00A0}", ''];
        yield 'only a zero-width space' => ["\u{200B}", ''];
        yield 'control and direction characters' => ["Men\x07sajes\u{202E}", 'Mensajes'];
        yield 'spaces a control character kept apart' => ["Mensajes \x07 nuevos", 'Mensajes nuevos'];
        yield 'not UTF-8' => ["Mensajes \xB1\x31", ''];
        yield 'as long as it may be' => [str_repeat('ñ', 20), str_repeat('ñ', 20)];
        yield 'too long' => [str_repeat('ñ', 21), str_repeat('ñ', 19).'…'];
        yield 'too long, cut after a space' => [str_repeat('ñ', 18).' '.str_repeat('a', 5), str_repeat('ñ', 18).'…'];
    }

    #[DataProvider('texts')]
    public function test_a_text_is_kept_on_one_line_of_plain_text(string $text, string $expected): void
    {
        $this->assertSame($expected, OneLineText::of($text, 20));
    }
}
