<?php

declare(strict_types=1);

namespace App\Application\PersonalData\DTOs;

use App\Domain\PersonalData\PersonalDataErasureOutcome;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * What a source did when asked to erase a person's data (core#1055): erased it (also when it kept
 * nothing), anonymized it (the rows stay, nothing in them names the person), or keeps some of it
 * for a while, until a date and for a reason the person is told (translated).
 */
final readonly class PersonalDataErasureDTO
{
    public const int MAX_REASON_LENGTH = 500;

    private function __construct(
        public PersonalDataErasureOutcome $outcome,
        public ?CarbonImmutable $retainedUntil,
        public ?string $retentionReason,
    ) {}

    public static function erased(): self
    {
        return new self(PersonalDataErasureOutcome::Erased, null, null);
    }

    public static function anonymized(): self
    {
        return new self(PersonalDataErasureOutcome::Anonymized, null, null);
    }

    /**
     * Whatever the name says, not only a law: also what the site keeps for a legitimate interest. The
     * contract does not tell them apart, so the reason does (core#1121): it must be true and say why
     * it is kept, naming a law only when that law makes the site keep it.
     *
     * @param  DateTimeInterface  $until  the day it will be erased, still to come; only its date counts
     */
    public static function retainedByLaw(DateTimeInterface $until, string $reason): self
    {
        if (trim($reason) === '' || mb_strlen($reason) > self::MAX_REASON_LENGTH) {
            throw new InvalidArgumentException('Data retained by law needs a reason of at most '.self::MAX_REASON_LENGTH.' characters.');
        }

        $day = CarbonImmutable::instance($until)->startOfDay();

        // A retention that already ended keeps nothing: what it covered must be erased now
        if (! $day->isAfter(CarbonImmutable::today($day->getTimezone()))) {
            throw new InvalidArgumentException('Data retained by law needs a day still to come.');
        }

        return new self(PersonalDataErasureOutcome::RetainedByLaw, $day, $reason);
    }
}
