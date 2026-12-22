<?php

declare(strict_types=1);

namespace App\Application\Payments\DTOs;

use InvalidArgumentException;

/**
 * One page of the payments a source holds since a day (core#1024), and the cursor of the next page (null
 * on the last one). The cursor is opaque to the caller: whatever the source needs to go on (an encoded
 * last id, say), never an offset that a new row would shift. Each payment is checked by the reader, so
 * one that breaks the contract does not take the page with it.
 */
final readonly class PaymentHistoryPageDTO
{
    /** The most payments the core asks for in one page */
    public const int MAX_LIMIT = 500;

    public const int MAX_CURSOR_LENGTH = 1024;

    /**
     * @param  list<PaymentDTO>  $payments
     *
     * @throws InvalidArgumentException when it does not hold a list of PaymentDTO, or the cursor is empty or too long
     */
    public function __construct(
        public array $payments,
        public ?string $nextCursor,
    ) {
        if (! $this->isListOfPayments($payments)) {
            throw new InvalidArgumentException('A payment history page holds a list of PaymentDTO.');
        }

        if ($nextCursor !== null && ($nextCursor === '' || strlen($nextCursor) > self::MAX_CURSOR_LENGTH)) {
            throw new InvalidArgumentException(sprintf('A payment history cursor is null on the last page, otherwise 1 to %d bytes.', self::MAX_CURSOR_LENGTH));
        }
    }

    public function isLast(): bool
    {
        return $this->nextCursor === null;
    }

    /** Read as mixed: a module may pass anything, whatever its PHPDoc says */
    private function isListOfPayments(mixed $payments): bool
    {
        return is_array($payments)
            && array_is_list($payments)
            && array_all($payments, static fn (mixed $payment): bool => $payment instanceof PaymentDTO);
    }
}
