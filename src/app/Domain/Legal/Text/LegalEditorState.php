<?php

declare(strict_types=1);

namespace App\Domain\Legal\Text;

/**
 * What a rich editor holds, as a fingerprint that does not change when the editor merely opens the text (core#1286).
 *
 * On opening, the editor wraps the inline content of each list item in a paragraph when it has none, and the browser
 * may give the same document back with its keys in another order. Neither is an edit, so the state is worked out
 * the way the editor does it before it is fingerprinted: the text a person never touched keeps its fingerprint
 * whatever the browser does to its shape.
 */
final class LegalEditorState
{
    /** The nodes the editor draws inside a line, as its schema declares them */
    private const array INLINE_NODES = ['text', 'hardBreak', 'image', 'mention', 'mergeTag'];

    public static function fingerprint(mixed $state): string
    {
        $normalised = is_array($state) ? self::canonical(self::listItems($state)) : $state;

        return hash('sha256', (string) json_encode($normalised));
    }

    /**
     * The same change the editor makes when it opens a text: in a list item, the consecutive inline nodes go in a
     * paragraph, and the first thing of the item is always a paragraph.
     *
     * @param  array<mixed>  $node
     * @return array<mixed>
     */
    private static function listItems(array $node): array
    {
        $isItem = ($node['type'] ?? null) === 'listItem';

        if (! array_key_exists('content', $node) || ! is_array($node['content'])) {
            if (! $isItem) {
                return $node;
            }

            $node['content'] = [];
        }

        $content = [];

        foreach ($node['content'] as $child) {
            $content[] = is_array($child) ? self::listItems($child) : $child;
        }

        if ($isItem) {
            $wrapped = [];
            $paragraph = null;

            foreach ($content as $child) {
                $type = is_array($child) ? ($child['type'] ?? null) : null;

                if (! in_array($type, self::INLINE_NODES, true)) {
                    $wrapped[] = $child;
                    $paragraph = null;

                    continue;
                }

                if ($paragraph === null) {
                    $wrapped[] = ['type' => 'paragraph', 'content' => []];
                    $paragraph = array_key_last($wrapped);
                }

                $wrapped[$paragraph]['content'][] = $child;
            }

            if (! is_array($wrapped[0] ?? null) || ($wrapped[0]['type'] ?? null) !== 'paragraph') {
                array_unshift($wrapped, ['type' => 'paragraph', 'content' => []]);
            }

            $content = $wrapped;
        }

        $node['content'] = $content;

        return $node;
    }

    /**
     * Keys in order, at every depth: a list keeps its order, an object does not have one.
     */
    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $value = array_map(self::canonical(...), $value);

        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
