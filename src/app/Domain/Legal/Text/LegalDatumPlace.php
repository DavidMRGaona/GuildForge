<?php

declare(strict_types=1);

namespace App\Domain\Legal\Text;

use App\Domain\Legal\Enums\LegalDatumPlaceKind;

/**
 * One place where a legal text says a datum (core#1286): the bytes covering it would change and the words around it.
 * It is for the screen and for the comparison made when covering: never stored nor logged.
 */
final readonly class LegalDatumPlace
{
    public function __construct(
        public LegalDatumPlaceKind $kind,
        /** First byte in the HTML */
        public int $from,
        /** The byte after the last one */
        public int $to,
        /** What is read before it in its paragraph (the end of it, when it is long) */
        public string $before,
        /** Exactly what is taken out, as it is read. For a link, its address (a part of it, when it is very long) */
        public string $match,
        /** What is read after it in its paragraph (the start of it, when it is long) */
        public string $after,
        /** Fingerprint of the whole paragraph and where the datum is in it. For a link, of its address and its text */
        public string $context,
        /** What a link says, when the place is its address */
        public ?string $linkText = null,
    ) {}
}
