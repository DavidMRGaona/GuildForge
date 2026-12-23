<?php

declare(strict_types=1);

namespace App\Application\PersonalData\DTOs;

use App\Domain\PersonalData\Exports\DataExportStatus;
use DateTimeImmutable;

/**
 * What the account settings show of the copies of the account's data (core#1058): how the last request
 * went (null when there is none), whether its file is gone from the disk, when another one may be asked
 * for (null: now) and the copy that can be downloaded, which may be an earlier one while the last is
 * being prepared.
 */
final readonly class DataExportStateDTO
{
    public function __construct(
        public ?DataExportStatus $status = null,
        public ?DateTimeImmutable $requestedAt = null,
        public bool $fileGone = false,
        public ?DateTimeImmutable $availableAt = null,
        public ?DataExportCopyDTO $copy = null,
    ) {}
}
