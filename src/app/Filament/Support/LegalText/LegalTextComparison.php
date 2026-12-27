<?php

declare(strict_types=1);

namespace App\Filament\Support\LegalText;

use App\Domain\Legal\Text\LegalDiffBlock;

/**
 * Two legal texts compared as the page shows them (core#1286, core#1307): what the partial
 * `filament.pages.legal-history.comparison` draws.
 */
final readonly class LegalTextComparison
{
    /**
     * @param  list<LegalDiffBlock>|null  $blocks  null when the texts are too long to compare
     * @param  bool  $sameText  they read the same
     * @param  bool  $sameWords  they read the same, but a link, an image or the format changes
     * @param  bool  $afterIsEmpty  the second text has nothing to read
     */
    public function __construct(
        public ?array $blocks,
        public bool $sameText,
        public bool $sameWords,
        public bool $afterIsEmpty,
    ) {}
}
