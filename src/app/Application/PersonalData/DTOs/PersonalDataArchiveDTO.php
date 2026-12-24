<?php

declare(strict_types=1);

namespace App\Application\PersonalData\DTOs;

/**
 * What building the ZIP of a person's data gave (core#1058): written whole, or not written at all with
 * the keys of the sources that failed (or classes and module names, as the reader gives them).
 * `$inactiveModules`: installed modules not running now, whose data is not in the file.
 * `$undeclaredModules`: running ones that did not say what they keep (core#1083), so it may lack something.
 * `$sourcesToReview`: keys of the ones that could not tell whose something is (core#1059): the file only says so.
 */
final readonly class PersonalDataArchiveDTO
{
    /**
     * @param  list<string>  $failedSources
     * @param  list<string>  $inactiveModules
     * @param  list<string>  $undeclaredModules
     * @param  list<string>  $sourcesToReview
     */
    private function __construct(
        public bool $written,
        public int $bytes,
        public array $failedSources,
        public array $inactiveModules,
        public array $undeclaredModules,
        public array $sourcesToReview = [],
    ) {}

    /**
     * @param  list<string>  $inactiveModules
     * @param  list<string>  $undeclaredModules
     * @param  list<string>  $sourcesToReview
     */
    public static function written(int $bytes, array $inactiveModules, array $undeclaredModules = [], array $sourcesToReview = []): self
    {
        return new self(true, $bytes, [], $inactiveModules, $undeclaredModules, $sourcesToReview);
    }

    /**
     * @param  list<string>  $failedSources
     */
    public static function failed(array $failedSources): self
    {
        return new self(false, 0, array_values(array_unique($failedSources)), [], []);
    }
}
