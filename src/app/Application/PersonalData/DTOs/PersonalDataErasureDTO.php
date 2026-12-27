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
 * With `$needsReview` (core#1059) it kept something because it cannot tell whose it is, and the request is
 * not answered until somebody looks into it. It touched nothing or, with `$restErased` (core#1381), it erased
 * everything but that. `$forStaff` then says what was found and where to sort it out to whoever answers it,
 * never to the person (core#1165).
 * With `$atLeast` (core#1165) the day is only the earliest one: nobody can say yet when it will be.
 */
final readonly class PersonalDataErasureDTO
{
    public const int MAX_REASON_LENGTH = 500;

    private function __construct(
        public PersonalDataErasureOutcome $outcome,
        public ?CarbonImmutable $retainedUntil,
        public ?string $retentionReason,
        public bool $needsReview = false,
        public bool $atLeast = false,
        public ?string $forStaff = null,
        public bool $restErased = false,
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

        return new self(PersonalDataErasureOutcome::RetainedByLaw, self::dayToCome($until), $reason);
    }

    /**
     * As retainedByLaw() when the day cannot be known yet (core#1165): somebody still holds the post, or has
     * not left the association. The person is told «at least until». Never to avoid working out a day that is known.
     *
     * @param  DateTimeInterface  $until  the earliest day it could be erased, still to come, as if what keeps it ended now
     */
    public static function retainedAtLeastUntil(DateTimeInterface $until, string $reason): self
    {
        self::assertReason($reason);

        return new self(PersonalDataErasureOutcome::RetainedByLaw, self::dayToCome($until), $reason, atLeast: true);
    }

    /**
     * Something was found and the source cannot tell whose it is (core#1059): several records share the
     * address, or it is marked as shared, and nothing was touched. Or, saying so with `$restErased`, everything
     * that is surely theirs is gone and only what could not be told apart is left, a telephone written next
     * to others for example. Whoever answers the request looks into it in the module, solves it there and
     * erases again. The outcome stays `RetainedByLaw`, so whoever does not know this mark
     * tells it as something kept, with its reason.
     *
     * @param  DateTimeInterface  $answerBy  the last day to answer whoever asked (a month, art. 12.3 GDPR)
     * @param  string  $reason  what the person is told
     * @param  string|null  $forStaff  only for whoever answers the request (core#1165): what was found and where it is
     *                                 sorted out. The panel shows it; nothing the person gets ever does
     * @param  bool  $restErased  something was erased, and only what could not be told apart is left (core#1381);
     *                            the core says it wherever it tells what was done, so the reason needs not
     */
    public static function needsReview(DateTimeInterface $answerBy, string $reason, ?string $forStaff = null, bool $restErased = false): self
    {
        self::assertReason($reason);

        if ($forStaff !== null) {
            self::assertReason($forStaff);
        }

        return new self(PersonalDataErasureOutcome::RetainedByLaw, self::dayToCome($answerBy), $reason, needsReview: true, forStaff: $forStaff, restErased: $restErased);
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

    private static function dayToCome(DateTimeInterface $until): CarbonImmutable
    {
        $day = CarbonImmutable::instance($until)->startOfDay();

        // A retention that already ended keeps nothing: what it covered must be erased now
        if (! $day->isAfter(CarbonImmutable::today($day->getTimezone()))) {
            throw new InvalidArgumentException('Data retained by law needs a day still to come.');
        }

        return $day;
    }

    private static function assertReason(string $reason): void
    {
        if (trim($reason) === '' || mb_strlen($reason) > self::MAX_REASON_LENGTH) {
            throw new InvalidArgumentException('Data that is retained needs a reason of at most '.self::MAX_REASON_LENGTH.' characters.');
        }
    }
}
