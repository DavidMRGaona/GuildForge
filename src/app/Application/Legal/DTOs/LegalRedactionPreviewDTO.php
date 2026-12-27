<?php

declare(strict_types=1);

namespace App\Application\Legal\DTOs;

/**
 * What covering a datum would do, counted before the person confirms (core#1286). It carries a bit of text around
 * the first places for the screen, never stored, and never the datum on its own.
 */
final readonly class LegalRedactionPreviewDTO
{
    public function __construct(
        /** How many times the version says it */
        public int $inVersion,
        /** In how many other versions (of any legal page) it can be covered: the last version of each page is never one */
        public int $inOtherVersions,
        /** Whether a text published or saved now still says it: it is changed in the editor, never here */
        public bool $inCurrentText,
        /** @var list<string> The pages whose last version says it and is left as it is (slugs, in the order of the pages) */
        public array $stillIn = [],
        /** @var list<LegalRedactionSnippetDTO> The first places that say it, with a bit of text around */
        public array $snippets = [],
        /** How many places of the version cut a word */
        public int $wordCuts = 0,
    ) {}
}
