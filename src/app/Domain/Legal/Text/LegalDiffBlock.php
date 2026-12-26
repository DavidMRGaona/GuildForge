<?php

declare(strict_types=1);

namespace App\Domain\Legal\Text;

use App\Domain\Legal\Enums\LegalDiffKind;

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

    /**
     * Same, Added or Removed when the whole paragraph is, null when it changed in part.
     */
    public function kind(): ?LegalDiffKind
    {
        $kinds = array_unique(array_map(static fn (LegalDiffSegment $segment): string => $segment->kind->value, $this->segments));

        return count($kinds) === 1 ? LegalDiffKind::from($kinds[0]) : null;
    }
}
