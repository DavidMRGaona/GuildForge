<?php

declare(strict_types=1);

namespace Tests\Unit\Legal;

use App\Domain\Legal\Text\LegalTextFingerprint;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LegalTextFingerprintTest extends TestCase
{
    private const string KEY = 'a-key';

    public function test_how_the_blocks_are_laid_out_does_not_change_a_text(): void
    {
        $this->assertSame(
            LegalTextFingerprint::of('<p>Uno</p><p>Dos <strong>tres</strong></p><ul><li>a</li></ul>', true, self::KEY),
            LegalTextFingerprint::of("<p>Uno</p>\r\n  <p>Dos   <strong>tres</strong> </p>\n<ul>\n  <li>a</li>\n</ul>", true, self::KEY),
        );
    }

    public function test_a_real_edit_changes_the_fingerprint_even_when_it_shows_little(): void
    {
        $text = LegalTextFingerprint::of('<p>Uno</p><p>Dos</p>', true, self::KEY);

        // A blank line, a space between a bold word and a link
        $this->assertNotSame($text, LegalTextFingerprint::of('<p>Uno</p><p></p><p>Dos</p>', true, self::KEY));
        $this->assertNotSame(
            LegalTextFingerprint::of('<p><strong>a</strong><a href="https://ejemplo.org">b</a></p>', true, self::KEY),
            LegalTextFingerprint::of('<p><strong>a</strong> <a href="https://ejemplo.org">b</a></p>', true, self::KEY),
        );
        $this->assertSame(
            LegalTextFingerprint::of('<p>Uno dos</p>', true, self::KEY),
            LegalTextFingerprint::of('<p>Uno   dos</p>', true, self::KEY),
            'A run of spaces shows as one',
        );
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function texts(): array
    {
        return [
            'nothing' => ['', true],
            'the empty paragraphs of the editor' => ['<p></p><p><br></p><p>&nbsp;</p>', true],
            'any other empty tags' => ['<h2></h2><ul><li><p><strong> </strong></p></li></ul><hr>', true],
            'a table with nothing in it' => ['<table><tr><td></td></tr></table>', true],
            'a comment' => ['<!-- por escribir -->', true],
            'characters nobody sees' => ["<p>\u{200B}&#160;\u{FEFF}</p>", true],
            'words' => ['<p>Algo</p>', false],
            'only a picture' => ['<p><img src="https://ejemplo.org/a.png"></p>', false],
            'only a video' => ['<iframe src="https://ejemplo.org/v"></iframe>', false],
            'only a number' => ['<p>0</p>', false],
        ];
    }

    #[DataProvider('texts')]
    public function test_a_text_is_blank_when_there_is_nothing_to_read_nor_to_look_at(string $html, bool $blank): void
    {
        $this->assertSame($blank, LegalTextFingerprint::blank($html));
    }

    public function test_the_switch_is_part_of_the_fingerprint(): void
    {
        $this->assertNotSame(LegalTextFingerprint::of('<p>Uno</p>', true, self::KEY), LegalTextFingerprint::of('<p>Uno</p>', false, self::KEY));
    }

    public function test_bytes_that_are_not_utf8_never_make_a_text_look_blank_or_equal_to_another(): void
    {
        $broken = "<p>Texto \xB1\xFF roto</p>";
        $other = "<p>Otro \xB1\xFF distinto</p>";

        $this->assertFalse(LegalTextFingerprint::blank($broken));
        $this->assertNotSame(LegalTextFingerprint::of($broken, true, self::KEY), LegalTextFingerprint::of($other, true, self::KEY));
    }

    public function test_another_key_gives_another_fingerprint_and_no_key_is_refused(): void
    {
        $this->assertNotSame(LegalTextFingerprint::of('<p>Uno</p>', true, 'a'), LegalTextFingerprint::of('<p>Uno</p>', true, 'b'));
        $this->assertNotSame(hash('sha256', "<p>Uno</p>\n1"), LegalTextFingerprint::of('<p>Uno</p>', true, self::KEY));

        $this->expectException(InvalidArgumentException::class);
        LegalTextFingerprint::of('<p>Uno</p>', true, '');
    }
}
