<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Legal;

use App\Infrastructure\Legal\LineDiff;
use App\Infrastructure\Legal\PlainTextLines;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class LineDiffTest extends TestCase
{
    #[Test]
    public function html_becomes_plain_lines_without_running_anything(): void
    {
        $lines = PlainTextLines::from('<h2>Uno</h2><p>Dos <a href="https://x.test" onclick="evil()">enlace</a><br>tres</p><ul><li>a &amp; b</li></ul><script>alert(1)</script>');

        $this->assertSame(['Uno', 'Dos enlace', 'tres', 'a & b', 'alert(1)'], $lines);
    }

    #[Test]
    public function escaped_markup_stays_text(): void
    {
        $this->assertSame(['<script>x</script>'], PlainTextLines::from('<p>&lt;script&gt;x&lt;/script&gt;</p>'));
    }

    #[Test]
    public function it_marks_removed_and_added_lines_and_folds_the_rest(): void
    {
        $saved = ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'old', 'i'];
        $template = ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'new', 'i'];

        $diff = LineDiff::compare($saved, $template);

        $this->assertSame(['type' => 'gap', 'text' => '6'], $diff[0]);
        $this->assertContains(['type' => 'removed', 'text' => 'old'], $diff);
        $this->assertContains(['type' => 'added', 'text' => 'new'], $diff);
        $this->assertNotContains(['type' => 'same', 'text' => 'a'], $diff);
    }

    #[Test]
    public function it_finds_a_moved_insertion(): void
    {
        $diff = LineDiff::compare(['a', 'c'], ['a', 'b', 'c']);

        $this->assertSame([
            ['type' => 'same', 'text' => 'a'],
            ['type' => 'added', 'text' => 'b'],
            ['type' => 'same', 'text' => 'c'],
        ], $diff);
    }

    #[Test]
    public function a_totally_different_text_is_all_removed_then_added(): void
    {
        $diff = LineDiff::compare(['x', 'y'], ['p']);

        $this->assertSame(['removed', 'removed', 'added'], array_column($diff, 'type'));
    }
}
