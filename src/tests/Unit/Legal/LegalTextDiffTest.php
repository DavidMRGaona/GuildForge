<?php

declare(strict_types=1);

namespace Tests\Unit\Legal;

use App\Domain\Legal\Enums\LegalDiffKind;
use App\Domain\Legal\Text\LegalTextDiff;
use PHPUnit\Framework\TestCase;

final class LegalTextDiffTest extends TestCase
{
    public function test_the_way_the_editor_writes_a_text_is_no_change(): void
    {
        $this->assertTrue(LegalTextDiff::same('<p>Uno</p><p>Dos</p>', "<p>Uno</p>\n\n<p>  Dos&nbsp;</p><p></p>"));
        $this->assertFalse(LegalTextDiff::same('<p>Uno</p>', '<p>Uno.</p>'));
    }

    public function test_it_tells_the_paragraphs_added_removed_and_changed(): void
    {
        $blocks = LegalTextDiff::compare(
            '<p>Primero</p><p>Se guarda 5 años</p><p>Quitado</p>',
            '<p>Primero</p><p>Se guarda 7 años</p><p>Nuevo</p>',
        );

        $this->assertNotNull($blocks);
        $this->assertSame(LegalDiffKind::Same, $blocks[0]->kind());
        $this->assertNull($blocks[1]->kind(), 'The second paragraph changed in part');
        $kinds = array_map(static fn ($segment): string => $segment->kind->value.':'.trim($segment->text), $blocks[1]->segments);
        $this->assertContains('removed:5', $kinds);
        $this->assertContains('added:7', $kinds);
        $this->assertSame(LegalDiffKind::Same, $blocks[1]->segments[0]->kind);
    }

    public function test_a_paragraph_with_no_pair_is_added_or_removed_whole(): void
    {
        $blocks = LegalTextDiff::compare('<p>Uno</p><p>Dos</p>', '<p>Uno</p>');

        $this->assertNotNull($blocks);
        $this->assertSame([LegalDiffKind::Same, LegalDiffKind::Removed], array_map(static fn ($block) => $block->kind(), $blocks));
    }

    public function test_texts_too_long_to_compare_give_nothing(): void
    {
        $long = str_repeat('<p>Un párrafo distinto %d</p>', 1);
        $before = '';
        $after = '';

        for ($i = 0; $i < 2100; $i++) {
            $before .= '<p>Antes '.$i.'</p>';
            $after .= '<p>Después '.$i.'</p>';
        }

        $this->assertNull(LegalTextDiff::compare($before, $after));
        unset($long);
    }

    public function test_two_paragraphs_with_little_in_common_are_one_removed_and_one_added_not_one_changed(): void
    {
        $blocks = LegalTextDiff::compare(
            '<p>Primero</p><p>Responsable: la asociación. Puede escribir a la dirección de contacto. Guardamos sus datos.</p><p>Último</p>',
            '<p>Primero</p><p>Plazos</p><p>Último</p>',
        );

        $this->assertNotNull($blocks);
        $this->assertSame(
            [LegalDiffKind::Same, LegalDiffKind::Removed, LegalDiffKind::Added, LegalDiffKind::Same],
            array_map(static fn ($block) => $block->kind(), $blocks),
        );
    }
}
