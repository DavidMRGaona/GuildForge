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
 * for a reason the person is told (translated): until a date, or without an end (core#1236), and
 * then `$retainedUntil` is null. Whoever shows until when something is kept says so in both cases.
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
        self::assertReason($reason);

        $day = CarbonImmutable::instance($until)->startOfDay();

        // A retention that already ended keeps nothing: what it covered must be erased now
        if (! $day->isAfter(CarbonImmutable::today($day->getTimezone()))) {
            throw new InvalidArgumentException('Data retained by law needs a day still to come.');
        }

        return new self(PersonalDataErasureOutcome::RetainedByLaw, $day, $reason);
    }

    /**
     * Kept with no day to erase it (core#1236), only because the administration switched off, on purpose,
     * the retention period that covers it: RetentionPolicyInterface::period() answered `null`. Never when
     * that period could not be read, nor to avoid working out a day. The reason must be as true as
     * the one of retainedByLaw(), and say that there is no date.
     */
    public static function retainedIndefinitely(string $reason): self
    {
        self::assertReason($reason);

        return new self(PersonalDataErasureOutcome::RetainedByLaw, null, $reason);
    }

    public function isRetainedIndefinitely(): bool
    {
        return $this->outcome === PersonalDataErasureOutcome::RetainedByLaw && ! $this->retainedUntil instanceof CarbonImmutable;
    }

    private static function assertReason(string $reason): void
    {
        if (trim($reason) === '' || mb_strlen($reason) > self::MAX_REASON_LENGTH) {
            throw new InvalidArgumentException('Data that is retained needs a reason of at most '.self::MAX_REASON_LENGTH.' characters.');
        }
    }
}
