<?php

declare(strict_types=1);

namespace Tests\Unit\Legal;

use App\Domain\Legal\Text\LegalEditorState;
use PHPUnit\Framework\TestCase;

final class LegalEditorStateTest extends TestCase
{
    /**
     * @param  list<array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    private function doc(array $items): array
    {
        return ['type' => 'doc', 'content' => [['type' => 'bulletList', 'content' => $items]]];
    }

    /**
     * @param  list<array<string, mixed>>  $content
     * @return array<string, mixed>
     */
    private function item(array $content): array
    {
        return ['type' => 'listItem', 'content' => $content];
    }

    public function test_a_list_item_the_editor_wraps_in_a_paragraph_keeps_its_fingerprint(): void
    {
        $stored = $this->doc([$this->item([['type' => 'text', 'text' => 'texto']])]);
        $opened = $this->doc([$this->item([['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'texto']]]])]);

        $this->assertSame(LegalEditorState::fingerprint($stored), LegalEditorState::fingerprint($opened));
    }

    public function test_a_nested_list_is_wrapped_the_way_the_editor_does(): void
    {
        $stored = $this->doc([$this->item([
            ['type' => 'text', 'text' => 'uno'],
            ['type' => 'hardBreak'],
            ['type' => 'text', 'text' => 'dos', 'marks' => [['type' => 'bold']]],
            ['type' => 'bulletList', 'content' => [$this->item([['type' => 'text', 'text' => 'anidado']])]],
        ])]);
        $opened = $this->doc([$this->item([
            ['type' => 'paragraph', 'content' => [
                ['type' => 'text', 'text' => 'uno'],
                ['type' => 'hardBreak'],
                ['type' => 'text', 'text' => 'dos', 'marks' => [['type' => 'bold']]],
            ]],
            ['type' => 'bulletList', 'content' => [$this->item([['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'anidado']]]])]],
        ])]);

        $this->assertSame(LegalEditorState::fingerprint($stored), LegalEditorState::fingerprint($opened));
    }

    public function test_an_item_that_starts_with_a_nested_list_or_has_nothing_gets_an_empty_paragraph(): void
    {
        $stored = $this->doc([$this->item([]), $this->item([['type' => 'orderedList', 'content' => []]])]);
        $opened = $this->doc([
            $this->item([['type' => 'paragraph', 'content' => []]]),
            $this->item([['type' => 'paragraph', 'content' => []], ['type' => 'orderedList', 'content' => []]]),
        ]);

        $this->assertSame(LegalEditorState::fingerprint($stored), LegalEditorState::fingerprint($opened));
    }

    public function test_an_item_with_a_paragraph_is_left_as_it_is(): void
    {
        $item = $this->doc([$this->item([['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'texto']]]])]);

        $this->assertSame(LegalEditorState::fingerprint($item), LegalEditorState::fingerprint($item));
        $this->assertNotSame(
            LegalEditorState::fingerprint($item),
            LegalEditorState::fingerprint($this->doc([$this->item([['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'otro']]]])])),
        );
    }

    public function test_the_order_of_the_keys_does_not_matter_but_the_order_of_the_content_does(): void
    {
        $one = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'attrs' => ['textAlign' => 'left', 'id' => 1], 'content' => []]]];
        $other = ['content' => [['content' => [], 'attrs' => ['id' => 1, 'textAlign' => 'left'], 'type' => 'paragraph']], 'type' => 'doc'];

        $this->assertSame(LegalEditorState::fingerprint($one), LegalEditorState::fingerprint($other));
        $this->assertNotSame(
            LegalEditorState::fingerprint(['type' => 'doc', 'content' => [['type' => 'text', 'text' => 'a'], ['type' => 'text', 'text' => 'b']]]),
            LegalEditorState::fingerprint(['type' => 'doc', 'content' => [['type' => 'text', 'text' => 'b'], ['type' => 'text', 'text' => 'a']]]),
        );
    }

    public function test_a_text_that_is_not_a_document_is_fingerprinted_as_it_is(): void
    {
        $this->assertSame(LegalEditorState::fingerprint('<p>a</p>'), LegalEditorState::fingerprint('<p>a</p>'));
        $this->assertNotSame(LegalEditorState::fingerprint('<p>a</p>'), LegalEditorState::fingerprint('<p>b</p>'));
        $this->assertNotSame(LegalEditorState::fingerprint(null), LegalEditorState::fingerprint(''));
    }
}
