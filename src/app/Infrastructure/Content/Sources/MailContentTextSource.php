<?php

declare(strict_types=1);

namespace App\Infrastructure\Content\Sources;

use App\Application\Content\Contracts\EditorTextSourceInterface;
use App\Application\Content\DTOs\EditorTextDTO;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Content\Enums\EditorImageOrigin;
use App\Domain\Content\ValueObjects\EditorImageFolder;
use App\Domain\Mail\Content\MailContentDocument;
use App\Infrastructure\Mail\Content\StoredMailContent;
use Illuminate\Support\Facades\DB;

/**
 * The blocks of the editable mails (core#1005): each customized mail keeps its block inside a JSON
 * row (`mail_content:<key>`), so each text is the block of one mail, identified by the mail's key,
 * and replacing it rewrites only the block under a row lock. Read from the table, never the cache.
 */
final readonly class MailContentTextSource implements EditorTextSourceInterface
{
    public function __construct(
        private StoredMailContent $stored,
        private SettingsServiceInterface $settings,
    ) {}

    public function type(): string
    {
        return 'mail';
    }

    public function folder(): EditorImageFolder
    {
        return EditorImageOrigin::Mail->folder();
    }

    public function texts(): iterable
    {
        foreach ($this->stored->all() as $key => $document) {
            if ($document->body !== null && $document->body !== '') {
                yield new EditorTextDTO($key, $document->body, 'mail#'.$key);
            }
        }
    }

    public function replace(EditorTextDTO $text, string $html): bool
    {
        // Read and written under a row lock: a save from the panel meanwhile is never overwritten
        $written = DB::transaction(function () use ($text, $html): bool {
            $document = $this->stored->read($text->id, lock: true);

            if (! $document instanceof MailContentDocument || $document->body !== $text->html) {
                return false;
            }

            $this->stored->write($text->id, $document->withBody($html));

            return true;
        });

        // Once committed, so nobody caches the old row again
        if ($written) {
            $this->settings->clearCache();
        }

        return $written;
    }
}
