<?php

declare(strict_types=1);

namespace App\Application\PersonalData\DTOs;

use App\Application\PersonalData\Enums\PersonalDataReadOutcome;
use App\Domain\PersonalData\PersonalDataErasureOutcome;

/**
 * What every source did with a person's data (core#1055), sorted by key. Read only when every source
 * erased: otherwise nothing was kept in the database (all or nothing), and `$failedSources` names what
 * failed. `$inactiveModules` names the installed modules not running now: they still keep whatever
 * they had, until they run again and the erasure is repeated.
 * `$undeclaredModules` names the running modules that offer no source and do not say they keep
 * nothing about people (core#1083): they may keep data this answer does not cover.
 */
final readonly class PersonalDataErasuresResultDTO
{
    /**
     * @param  list<PersonalDataSourceErasureDTO>  $erasures
     * @param  list<string>  $failedSources  source keys, or classes when no key could be read; `modules` when the installed modules could not be read
     * @param  list<string>  $inactiveModules  modules not running now or uninstalled leaving their data, whose data was left out
     * @param  list<string>  $undeclaredModules  running modules that did not say what they keep
     */
    private function __construct(
        public PersonalDataReadOutcome $outcome,
        public array $erasures,
        public array $failedSources,
        public array $inactiveModules,
        public array $undeclaredModules,
    ) {}

    /**
     * @param  list<PersonalDataSourceErasureDTO>  $erasures
     * @param  list<string>  $inactiveModules  modules not running now or uninstalled leaving their data: their data is not in the answer
     * @param  list<string>  $undeclaredModules  running modules that did not say what they keep
     */
    public static function read(array $erasures, array $inactiveModules = [], array $undeclaredModules = []): self
    {
        return new self(PersonalDataReadOutcome::Read, $erasures, [], $inactiveModules, $undeclaredModules);
    }

    /**
     * @param  list<string>  $failedSources
     */
    public static function failed(array $failedSources): self
    {
        return new self(PersonalDataReadOutcome::Failed, [], array_values(array_unique($failedSources)), [], []);
    }

    /**
     * What the site keeps, with why and until when; `$erasure->retainedUntil` is null for what is kept
     * without an end (core#1236).
     *
     * @return list<PersonalDataSourceErasureDTO>
     */
    public function retainedByLaw(): array
    {
        return array_values(array_filter(
            $this->erasures,
            static fn (PersonalDataSourceErasureDTO $source): bool => $source->erasure->outcome === PersonalDataErasureOutcome::RetainedByLaw,
        ));
    }

    /**
     * Of what the site keeps, what has no day to be erased (core#1236).
     *
     * @return list<PersonalDataSourceErasureDTO>
     */
    public function retainedIndefinitely(): array
    {
        return array_values(array_filter(
            $this->erasures,
            static fn (PersonalDataSourceErasureDTO $source): bool => $source->erasure->isRetainedIndefinitely(),
        ));
    }

    /**
     * Of what the site keeps, what is left because its source cannot tell whose it is (core#1059), everything
     * it has or only a part: the request is not answered until somebody looks into it.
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

    public function isRead(): bool
    {
        return $this->outcome === PersonalDataReadOutcome::Read;
    }
}
