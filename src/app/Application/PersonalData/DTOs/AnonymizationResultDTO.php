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
     * @param  list<PersonalDataSourceErasureDTO>  $erasures  what every source did (core#1059)
     * @param  bool  $followUpFailed  the account is anonymized, but something that comes after failed (core#1059)
     */
    public function __construct(
        public array $inactiveModules = [],
        public bool $addressUnreadable = false,
        public array $undeclaredModules = [],
        public array $retainedIndefinitely = [],
        public array $erasures = [],
        public bool $followUpFailed = false,
    ) {}

    public function withFollowUpFailed(): self
    {
        return new self($this->inactiveModules, $this->addressUnreadable, $this->undeclaredModules, $this->retainedIndefinitely, $this->erasures, true);
    }

    /**
     * What is left because its source cannot tell whose it is (core#1059): everything it has, or only a part.
     *
     * @return list<PersonalDataSourceErasureDTO>
     */
    public function needingReview(): array
    {
        return array_values(array_filter(
            $this->erasures,
            static fn (PersonalDataSourceErasureDTO $source): bool => $source->erasure->needsReview,
        ));
    }

    public function isComplete(): bool
    {
        return $this->inactiveModules === [] && $this->undeclaredModules === [] && $this->retainedIndefinitely === [] && $this->needingReview() === [] && ! $this->followUpFailed && ! $this->addressUnreadable;
    }
}
