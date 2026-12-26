<?php

declare(strict_types=1);

namespace App\Application\Legal\DTOs;

/**
 * What covering a datum would do, counted before the person confirms (core#1286). Never carries the datum.
 */
final readonly class LegalRedactionPreviewDTO
{
    public function __construct(
        /** How many times the version says it */
        public int $inVersion,
        /** In how many other versions (of any legal page) it appears */
        public int $inOtherVersions,
        /** Whether a text published or saved now still says it: it is changed in the editor, never here */
        public bool $inCurrentText,
    ) {}
}
