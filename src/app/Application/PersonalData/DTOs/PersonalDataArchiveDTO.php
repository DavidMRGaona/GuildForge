<?php

declare(strict_types=1);

namespace App\Application\PersonalData\DTOs;

/**
 * What building the ZIP of a person's data gave (core#1058): written whole, or not written at all with
 * the keys of the sources that failed (or classes and module names, as the reader gives them).
 * `$inactiveModules`: installed modules not running now, whose data is not in the file.
 */
final readonly class PersonalDataArchiveDTO
{
    /**
     * @param  list<string>  $failedSources
     * @param  list<string>  $inactiveModules
     */
    private function __construct(
        public bool $written,
        public int $bytes,
        public array $failedSources,
        public array $inactiveModules,
    ) {}

    /**
     * @param  list<string>  $inactiveModules
     */
    public static function written(int $bytes, array $inactiveModules): self
    {
        return new self(true, $bytes, [], $inactiveModules);
    }

    /**
     * @param  list<string>  $failedSources
     */
    public static function failed(array $failedSources): self
    {
        return new self(false, 0, array_values(array_unique($failedSources)), []);
    }
}
