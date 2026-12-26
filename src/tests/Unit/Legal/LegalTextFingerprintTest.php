<?php

declare(strict_types=1);

namespace Tests\Unit\Legal;

use App\Domain\Legal\Text\LegalTextFingerprint;
use PHPUnit\Framework\TestCase;

final class LegalTextFingerprintTest extends TestCase
{
    public function test_the_way_the_editor_writes_a_text_does_not_change_it(): void
    {
        $this->assertSame(
            LegalTextFingerprint::of('<p>Uno</p><p>Dos</p>', true),
            LegalTextFingerprint::of("<p>Uno</p>\r\n  <p>&nbsp;</p>\n<p>Dos</p>", true),
        );
    }

    public function test_a_text_with_empty_paragraphs_only_is_blank(): void
    {
        $this->assertTrue(LegalTextFingerprint::blank('<p></p><p><br></p><p>&nbsp;</p>'));
        $this->assertFalse(LegalTextFingerprint::blank('<p>Algo</p>'));
    }

    public function test_the_switch_is_part_of_the_fingerprint(): void
    {
        $this->assertNotSame(LegalTextFingerprint::of('<p>Uno</p>', true), LegalTextFingerprint::of('<p>Uno</p>', false));
    }

    public function test_bytes_that_are_not_utf8_never_make_a_text_look_blank_or_equal_to_another(): void
    {
        $broken = "<p>Texto \xB1\xFF roto</p>";
        $other = "<p>Otro \xB1\xFF distinto</p>";

        $this->assertFalse(LegalTextFingerprint::blank($broken));
        $this->assertNotSame(LegalTextFingerprint::of($broken, true), LegalTextFingerprint::of($other, true));
    }
}
