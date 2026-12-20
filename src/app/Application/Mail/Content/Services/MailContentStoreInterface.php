<?php

declare(strict_types=1);

namespace App\Application\Mail\Content\Services;

use App\Domain\Mail\Content\MailContentDocument;

/**
 * Where what the association changed in each editable mail is kept (core#1005): one settings row
 * per mail. A mail with no readable document goes out as its module wrote it.
 */
interface MailContentStoreInterface
{
    public const string PREFIX = 'mail_content:';

    /** The mail's stored content, through the settings cache (fresh in every job); null when not customized or unreadable */
    public function find(string $key): ?MailContentDocument;

    public function save(string $key, MailContentDocument $document): void;

    /** Back to the module's text: the row is emptied */
    public function reset(string $key): void;

    /**
     * The keys of the mails with stored content, read from the table, sorted.
     *
     * @return list<string>
     */
    public function customizedKeys(): array;
}
