<?php

declare(strict_types=1);

namespace App\Infrastructure\Payments;

use App\Domain\Payments\PaymentNotice;
use Closure;

/**
 * One notice given inside a transaction (core#1024). Only its commit callback, `committed(...)`, holds
 * it, so it goes away with the callback when the savepoint it was given in rolls back.
 */
final readonly class PendingPaymentNotice
{
    /**
     * @param  PendingPaymentNotices  $siblings  every notice about the same payment in the same outermost transaction
     * @param  Closure(PaymentNotice): void  $announce
     */
    public function __construct(
        public PaymentNotice $notice,
        private PendingPaymentNotices $siblings,
        private Closure $announce,
    ) {
        $siblings->add($this);
    }

    public function committed(): void
    {
        $strongest = $this->siblings->take();

        if ($strongest instanceof PaymentNotice) {
            ($this->announce)($strongest);
        }
    }
}
