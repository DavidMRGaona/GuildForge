<?php

declare(strict_types=1);

namespace App\Application\Content\Contracts;

/**
 * Marks an editor text source whose texts are never rewritten (core#1286): the saved versions of the legal
 * pages say what a page showed on a day, so the move command only reads them to know which local files they still
 * name, and keeps those copies. It does not plan, count or report their images as something to move.
 */
interface ReadsEditorTextsOnly extends EditorTextSourceInterface {}
