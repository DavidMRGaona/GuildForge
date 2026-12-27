<?php

declare(strict_types=1);

namespace App\Filament\Support\LegalText;

use App\Application\Content\Services\RichTextSanitizerInterface;
use App\Domain\Content\Enums\EditorImageOrigin;
use App\Domain\Legal\Text\LegalTextDiff;
use App\Domain\Legal\Text\LegalTextFingerprint;

/**
 * Compares two legal texts for the panel: a version of the history with the text now (core#1286), or the stored text
 * with the template of the site (core#1307). Both come as the page shows them, with their labels filled in.
 */
final readonly class LegalTextComparer
{
    public function __construct(
        private RichTextSanitizerInterface $sanitizer,
    ) {}

    public function compare(string $before, string $after): LegalTextComparison
    {
        $sameText = LegalTextDiff::same($before, $after);

        return new LegalTextComparison(
            blocks: LegalTextDiff::compare($before, $after),
            sameText: $sameText,
            sameWords: $sameText && $this->markup($before) !== $this->markup($after),
            afterIsEmpty: LegalTextDiff::blocks($after) === [],
        );
    }

    /**
     * The page a text draws: its cleaned HTML, apart from the blanks between tags.
     */
    private function markup(string $html): string
    {
        return LegalTextFingerprint::normalise($this->sanitizer->sanitize($html, EditorImageOrigin::Legal));
    }
}
