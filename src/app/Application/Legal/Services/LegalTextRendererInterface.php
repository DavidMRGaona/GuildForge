<?php

declare(strict_types=1);

namespace App\Application\Legal\Services;

/**
 * A legal text as the page shows it (core#1286): the labels filled in and the HTML cleaned. It reads the data it
 * fills in now, never the page's own text, and says nothing of whether a page is published.
 */
interface LegalTextRendererInterface
{
    public function render(string $content): string;
}
