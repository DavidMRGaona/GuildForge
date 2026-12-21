<?php

declare(strict_types=1);

namespace App\Application\Payments\DTOs;

use App\Application\Payments\PaymentDay;
use App\Application\Payments\PaymentText;
use App\Domain\Activity\ActivityIdentifierRule;
use App\Domain\Payments\PaymentMethod;

/**
 * One payment a module received, as it is now (core#1024). Nothing about who paid: whoever shows it
 * asks the source with describe(), for the person viewing.
 *
 * Building it never throws: what breaks the contract is said by invalidReason(), so the core leaves
 * out that payment alone instead of the whole history page it came in.
 */
final readonly class PaymentDTO
{
    public const string CURRENCY = 'EUR';

    public const int CONCEPT_MAX_LENGTH = 200;

    /** The record's own id, kept in lower case when it is a UUID */
    public string $id;

    /** One line of plain text, without control or format characters, cut to CONCEPT_MAX_LENGTH */
    public string $concept;

    /**
     * @param  string  $id  the record's own id: stable, never a title
     * @param  int  $amountCents  euro cents, more than 0; never worked out with floats
     * @param  string  $paidOn  calendar day in the display zone, `YYYY-MM-DD`, not an instant
     * @param  string  $concept  what was paid («Cuota 2027»), never who paid it nor any personal data
     * @param  string  $currency  only EUR is accepted; pass the record's own, so another one is refused
     */
    public function __construct(
        string $id,
        public int $amountCents,
        public string $paidOn,
        public PaymentMethod $method,
        string $concept,
        public string $currency = self::CURRENCY,
    ) {
        $this->id = ActivityIdentifierRule::stableId($id) ?? $id;
        $this->concept = PaymentText::oneLine($concept, self::CONCEPT_MAX_LENGTH);
    }

    /**
     * What the contract refuses in it (`id`, `amount`, `currency`, `day` or `concept`), or null when
     * it is a valid payment.
     */
    public function invalidReason(): ?string
    {
        return match (true) {
            ! ActivityIdentifierRule::isStableId($this->id) => 'id',
            $this->amountCents <= 0 => 'amount',
            $this->currency !== self::CURRENCY => 'currency',
            ! PaymentDay::isValid($this->paidOn) => 'day',
            $this->concept === '' => 'concept',
            default => null,
        };
    }
}
