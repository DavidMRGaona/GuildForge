<?php

declare(strict_types=1);

namespace App\Application\PersonalData\DTOs;

use DateTimeImmutable;

/**
 * A copy of the account's data ready to download (core#1058). `$inactiveModules` and `$undeclaredModules`
 * hold module names: the ones it leaves out, and the ones that did not say what they keep.
 */
final readonly class DataExportCopyDTO
{
    /**
     * @param  list<string>  $inactiveModules
     * @param  list<string>  $undeclaredModules
     */
    public function __construct(
        public string $id,
        public DateTimeImmutable $readyAt,
        public DateTimeImmutable $expiresAt,
        public array $inactiveModules,
        public array $undeclaredModules,
    ) {}
}
