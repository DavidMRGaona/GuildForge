<?php

declare(strict_types=1);

namespace App\Infrastructure\Mail\Content;

use App\Application\Mail\Content\Services\MailContentStoreInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Mail\Content\MailContentDocument;
use Illuminate\Support\Facades\DB;

/**
 * Editable mail content in the settings table (core#1005), one row `mail_content:<key>` per mail
 * holding the versioned JSON document; an empty row means «not customized».
 */
final readonly class SettingsMailContentStore implements MailContentStoreInterface
{
    public function __construct(
        private SettingsServiceInterface $settings,
    ) {}

    public function find(string $key): ?MailContentDocument
    {
        return MailContentDocument::fromJson($this->settings->get(self::PREFIX.$key));
    }

    public function save(string $key, MailContentDocument $document): void
    {
        $this->settings->set(self::PREFIX.$key, $document->toJson());
    }

    public function reset(string $key): void
    {
        $this->settings->set(self::PREFIX.$key, '');
    }

    public function customizedKeys(): array
    {
        // `_` matches any character in LIKE, and SQLite has no default escape: the prefix is checked again
        /** @var list<string> $rows */
        $rows = DB::table('settings')
            ->where('key', 'like', self::PREFIX.'%')
            ->whereNotNull('value')
            ->where('value', '!=', '')
            ->orderBy('key')
            ->pluck('key')
            ->all();

        return array_values(array_map(
            static fn (string $row): string => substr($row, strlen(self::PREFIX)),
            array_filter($rows, static fn (string $row): bool => str_starts_with($row, self::PREFIX)),
        ));
    }
}
