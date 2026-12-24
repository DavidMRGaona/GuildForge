<?php

declare(strict_types=1);

namespace App\Application\Legal\Services;

/**
 * Fills the retention labels of a legal text (core#1061) with the periods in force.
 *
 * Whoever shows a legal text to people (the public page, and through it the search index) goes
 * through LegalPageServiceInterface, which calls this; code that shows `legal_*_content` any other
 * way must call it too, or the label would show as it was written.
 */
interface RetentionLabelsInterface
{
    /**
     * The text with every label replaced by escaped text. Never throws: when the periods cannot be
     * read each label becomes a sentence with no number in it, and a period that is switched off
     * changes its clause so it promises nothing.
     */
    public function resolve(string $html): string;
}
