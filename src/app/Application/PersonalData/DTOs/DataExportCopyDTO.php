<?php

declare(strict_types=1);

namespace App\Application\PersonalData\DTOs;

use DateTimeImmutable;

/**
 * A copy of the account's data ready to download (core#1058). `$inactiveModules` holds module names.
 */
final readonly class DataExportCopyDTO
{
    /**
     * @param  list<string>  $inactiveModules
     */
    public function __construct(
        public string $id,
        public DateTimeImmutable $readyAt,
        public DateTimeImmutable $expiresAt,
        public array $inactiveModules,
    ) {}
}
