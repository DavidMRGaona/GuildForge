<?php

declare(strict_types=1);

namespace App\Application\Association\Grants\DTOs;

use App\Application\Payments\PaymentDay;
use App\Domain\Activity\ActivityIdentifierRule;
use App\Domain\Association\Grants\Exceptions\InvalidReceivedGrantException;
use App\Domain\Association\Grants\ReceivedGrantRule;

/**
 * A grant somebody awarded to the association, as it is now (core#1026). Never what it was spent
 * on, its vouchers, its report or its notes.
 *
 * Its texts were written for whoever keeps the books and may name people: nobody publishes them
 * without a person reading them first. They are kept on one line, without control or format
 * characters, and cut to their maximum.
 */
final readonly class ReceivedGrantDTO
{
    public const int GRANTOR_MAX_LENGTH = 150;

    public const int REFERENCE_MAX_LENGTH = 120;

    public const int PURPOSE_MAX_LENGTH = 1000;

    /** The record's own id, kept in lower case when it is a UUID */
    public string $id;

    public string $grantor;

    public string $reference;

    public ?string $purpose;

    /**
     * @param  string  $id  the record's own id: stable, never a title
     * @param  string  $grantor  who gives it
     * @param  string  $reference  the call it is of, or its file number
     * @param  string|null  $purpose  what it is given for; blank is none
     * @param  string  $awardedOn  calendar day, `YYYY-MM-DD`, not an instant
     * @param  int  $awardedCents  euro cents, above zero
     * @param  int  $receivedCents  euro cents that have come in until now, whatever was returned later
     * @param  int  $returnedCents  euro cents given back until now
     *
     * @throws InvalidReceivedGrantException when it breaks any of these
     */
    public function __construct(
        string $id,
        string $grantor,
        string $reference,
        ?string $purpose,
        public string $awardedOn,
        public int $awardedCents,
        public int $receivedCents,
        public int $returnedCents,
    ) {
        $this->id = ActivityIdentifierRule::stableId($id) ?? throw InvalidReceivedGrantException::breaking(ReceivedGrantRule::UnstableId, null);
        $this->grantor = $this->oneLine($grantor, self::GRANTOR_MAX_LENGTH) ?? throw InvalidReceivedGrantException::breaking(ReceivedGrantRule::BlankGrantor, $this->id);
        $this->reference = $this->oneLine($reference, self::REFERENCE_MAX_LENGTH) ?? throw InvalidReceivedGrantException::breaking(ReceivedGrantRule::BlankReference, $this->id);
        $this->purpose = $this->oneLine((string) $purpose, self::PURPOSE_MAX_LENGTH);

        if (! PaymentDay::isValid($awardedOn)) {
            throw InvalidReceivedGrantException::breaking(ReceivedGrantRule::InvalidDay, $this->id);
        }

        if ($awardedCents <= 0) {
            throw InvalidReceivedGrantException::breaking(ReceivedGrantRule::NothingAwarded, $this->id);
        }

        if ($receivedCents < 0 || $returnedCents < 0) {
            throw InvalidReceivedGrantException::breaking(ReceivedGrantRule::NegativeAmount, $this->id);
        }
    }

    /**
     * Null when nothing is left; text that is not valid UTF-8 comes out empty.
     */
    private function oneLine(string $text, int $maxLength): ?string
    {
        $oneLine = (string) preg_replace(['/[\p{Cc}\p{Cf}\s]*\s[\p{Cc}\p{Cf}\s]*/u', '/[\p{Cc}\p{Cf}]/u'], [' ', ''], $text);
        $oneLine = trim($oneLine);

        if (mb_strlen($oneLine) > $maxLength) {
            $oneLine = rtrim(mb_substr($oneLine, 0, $maxLength - 1)).'…';
        }

        return $oneLine === '' ? null : $oneLine;
    }
}
