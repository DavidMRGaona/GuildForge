<?php

declare(strict_types=1);

namespace App\Domain\Legal\Text;

/**
 * A paragraph of the comparison: the same in both, only in one of them, or changed (its words tell what changed).
 */
final readonly class LegalDiffBlock
{
    /**
     * @param  list<LegalDiffSegment>  $segments
     */
    public function __construct(
        public array $segments,
    ) {}
}
