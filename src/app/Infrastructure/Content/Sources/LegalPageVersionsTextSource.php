<?php

declare(strict_types=1);

namespace App\Infrastructure\Content\Sources;

use App\Application\Content\Contracts\ReadsEditorTextsOnly;
use App\Application\Content\DTOs\EditorTextDTO;
use App\Domain\Content\Enums\EditorImageOrigin;
use App\Domain\Content\ValueObjects\EditorImageFolder;
use Illuminate\Support\Facades\DB;

/**
 * The saved versions of the legal pages (core#1286). They are read, so a local image an old version still
 * names keeps its copy, and never rewritten: a version says what the page showed that day.
 */
final class LegalPageVersionsTextSource implements ReadsEditorTextsOnly
{
    private const int CHUNK_SIZE = 200;

    public function type(): string
    {
        return 'legal_versions';
    }

    public function folder(): EditorImageFolder
    {
        return EditorImageOrigin::Legal->folder();
    }

    public function texts(): iterable
    {
        foreach (DB::table('legal_page_versions')->select(['id', 'content'])->whereNotNull('content')->lazyById(self::CHUNK_SIZE) as $row) {
            if (is_string($row->content) && $row->content !== '') {
                yield new EditorTextDTO((string) $row->id, $row->content, 'legal_page_versions#'.$row->id);
            }
        }
    }

    public function replace(EditorTextDTO $text, string $html): bool
    {
        return false;
    }
}
