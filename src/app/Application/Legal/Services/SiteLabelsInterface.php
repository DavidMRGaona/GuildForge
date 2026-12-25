<?php

declare(strict_types=1);

namespace App\Application\Legal\Services;

/**
 * Fills in the labels of a legal text that say what this site does (core#1307, see SiteLabel).
 */
interface SiteLabelsInterface
{
    /**
     * The text with its labels worked out for the modules running now, as HTML with every value escaped.
     * It never throws: a list that cannot be read whole is replaced by a sentence that says so, never by
     * part of it.
     */
    public function resolve(string $html): string;
}
