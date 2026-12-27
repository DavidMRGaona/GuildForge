<?php

declare(strict_types=1);

namespace App\Application\Legal\Services;

use App\Domain\Legal\Enums\LegalTextKind;
use App\Domain\Legal\Exceptions\LegalHistoryNotWritableException;

/**
 * A legal text as the page shows it (core#1286): the labels filled in and the HTML cleaned. It reads the data it
 * fills in now, never the page's own text, and says nothing of whether a page is published.
 */
interface LegalTextRendererInterface
{
    /**
     * The labels of an assembled policy are filled in Spanish, the only language it is put together in, whatever the
     * language of the site.
     */
    public function render(string $content, LegalTextKind $kind = LegalTextKind::Own): string;

    /**
     * The same, for what a version keeps: a label that could not be worked out would show as a sentence saying so,
     * and that sentence must not be kept as the text of a page.
     *
     * @throws LegalHistoryNotWritableException when any label could not be read now
     */
    public function renderReadable(string $content, LegalTextKind $kind = LegalTextKind::Own): string;

    /**
     * The same, or null when a label could not be read now, for whoever goes on without it. Safe inside a
     * transaction: a label that fails with an SQL error does not leave it aborted.
     */
    public function renderReadableOrNull(string $content, LegalTextKind $kind = LegalTextKind::Own): ?string;
}
