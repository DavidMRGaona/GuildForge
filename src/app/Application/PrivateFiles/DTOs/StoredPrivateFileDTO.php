<?php

declare(strict_types=1);

namespace App\Application\PrivateFiles\DTOs;

use App\Domain\PrivateFiles\PrivateFileKind;

/**
 * A file the private store keeps (core#1015). The module stores the path and the kind with its record: the
 * path to open or release the file, the kind to answer its download.
 */
final readonly class StoredPrivateFileDTO
{
    public function __construct(
        /** Folder and random id, relative to the site's prefix (`transparency/documents/<uuid>`) */
        public string $path,
        public PrivateFileKind $kind,
        public int $bytes,
    ) {}
}
