<?php

declare(strict_types=1);

namespace App\Application\PersonalData\DTOs;

/**
 * What an anonymization could not reach (core#1055), or leaves kept without an end (core#1236), for
 * whoever asked for it to be told. The account itself is anonymized in every case.
 */
final readonly class AnonymizationResultDTO
{
    /**
     * @param  list<string>  $inactiveModules  modules not running or uninstalled, which keep their data
     * @param  bool  $addressUnreadable  the stored verified address could not be read: what was kept
     *                                   under it, and not under the account's id, was not looked for
     * @param  list<string>  $undeclaredModules  running modules that did not say what they keep (core#1083)
     * @param  list<PersonalDataSourceErasureDTO>  $retainedIndefinitely  what is kept with no day to be erased, and why
     */
    public function __construct(
        public array $inactiveModules = [],
        public bool $addressUnreadable = false,
        public array $undeclaredModules = [],
        public array $retainedIndefinitely = [],
    ) {}

    public function isComplete(): bool
    {
        return $this->inactiveModules === [] && $this->undeclaredModules === [] && $this->retainedIndefinitely === [] && ! $this->addressUnreadable;
    }
}
