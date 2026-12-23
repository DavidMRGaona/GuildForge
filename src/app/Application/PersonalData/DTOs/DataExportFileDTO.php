<?php

declare(strict_types=1);

namespace App\Application\PersonalData\DTOs;

use DateTimeImmutable;

/**
 * The file of a copy being downloaded (core#1058), already open: once here, deleting it does not cut
 * the download. `$stream` is null when the file is gone from the disk.
 */
final readonly class DataExportFileDTO
{
    /**
     * @param  resource|null  $stream
     */
    public function __construct(
        public mixed $stream,
        public int $bytes,
        public DateTimeImmutable $readyAt,
    ) {}
}
