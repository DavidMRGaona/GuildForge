<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Exports;

use App\Application\PersonalData\DTOs\PersonalDataAttachmentDTO;
use Illuminate\Support\Number;

/**
 * What became of a file of the person in the copy (core#1155), for both of its versions.
 */
final readonly class ArchivedAttachment
{
    public const string INCLUDED = 'included';

    /** No room left for it: the person asks the association for it */
    public const string LEFT_OUT = 'left_out';

    /** The site does not have it any more */
    public const string GONE = 'gone';

    /**
     * @param  string  $name  safe to show and to name a file
     * @param  string|null  $file  its path inside the ZIP, only when included
     */
    public function __construct(
        private PersonalDataAttachmentDTO $attachment,
        public string $status,
        public string $name,
        public ?string $file = null,
    ) {}

    /** As people read it: «3,2 MB» */
    public function size(): string
    {
        return (string) Number::withLocale(app()->getLocale(), fn (): string => Number::fileSize($this->attachment->bytes, maxPrecision: 1));
    }

    /** Included, and of a kind that runs nothing when somebody follows the link */
    public function isLinked(): bool
    {
        return $this->status === self::INCLUDED && ArchiveFileNames::mayBeLinked($this->name);
    }

    /** Relative address for the page, each part of the path escaped */
    public function href(): string
    {
        return implode('/', array_map(rawurlencode(...), explode('/', (string) $this->file)));
    }

    /**
     * @return array<string, string|int|null>
     */
    public function toJson(): array
    {
        return [
            'name' => $this->attachment->name,
            'type' => $this->attachment->contentType,
            'bytes' => $this->attachment->bytes,
            'status' => $this->status,
            'file' => $this->file,
        ];
    }
}
