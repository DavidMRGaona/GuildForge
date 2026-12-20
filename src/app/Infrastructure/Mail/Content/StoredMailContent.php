<?php

declare(strict_types=1);

namespace App\Infrastructure\Mail\Content;

use App\Application\Mail\Content\Services\MailContentStoreInterface;
use App\Domain\Mail\Content\MailContentDocument;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The stored content of the editable mails as the table holds it (core#1005), never the settings
 * cache, for whoever must not miss a use of an image: the media library and the editor image mover.
 * A row that holds something unreadable throws, so no image looks unused because of it.
 */
final class StoredMailContent
{
    /**
     * Every customized mail, key => document.
     *
     * @return array<string, MailContentDocument>
     */
    public function all(): array
    {
        /** @var array<string, string|null> $rows */
        $rows = DB::table('settings')
            ->where('key', 'like', MailContentStoreInterface::PREFIX.'%')
            ->orderBy('key')
            ->pluck('value', 'key')
            ->all();

        $documents = [];

        foreach ($rows as $row => $value) {
            if (! str_starts_with($row, MailContentStoreInterface::PREFIX)) {
                continue;
            }

            $document = $this->parse($value);

            if ($document instanceof MailContentDocument) {
                $documents[substr($row, strlen(MailContentStoreInterface::PREFIX))] = $document;
            }
        }

        return $documents;
    }

    /** One mail's document, optionally under a row lock; null when not customized */
    public function read(string $key, bool $lock = false): ?MailContentDocument
    {
        $query = DB::table('settings')->where('key', MailContentStoreInterface::PREFIX.$key);

        if ($lock) {
            $query->lockForUpdate();
        }

        $value = $query->value('value');

        return $this->parse(is_string($value) ? $value : null);
    }

    /** Writes a document straight to its row, with no model events; the caller clears the settings cache */
    public function write(string $key, MailContentDocument $document): void
    {
        DB::table('settings')
            ->where('key', MailContentStoreInterface::PREFIX.$key)
            ->update(['value' => $document->toJson()]);
    }

    private function parse(?string $value): ?MailContentDocument
    {
        if ($value === null || $value === '') {
            return null;
        }

        return MailContentDocument::fromJson($value)
            ?? throw new RuntimeException('A stored editable mail content could not be read.');
    }
}
