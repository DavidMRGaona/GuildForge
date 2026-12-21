<?php

declare(strict_types=1);

namespace App\Application\Payments\Services;

/**
 * How a module says something happened to one of its payments (core#1024), inside the change's
 * transaction or after it. PaymentAnnounced is dispatched once the transaction commits (at once outside
 * one), never when it rolls back, and never while an impersonation lasts. A payment announced several
 * times in one transaction is announced once, with the strongest notice whatever their order:
 * `withdrawn`, then `recorded`, then `changed`; a notice given in a savepoint that rolled back does not
 * count. It never throws: an invalid type or id is dropped with a warning, and a listener's failure
 * never undoes the change; a withdrawal that could not be announced is always logged with its id.
 */
interface PaymentPublisherInterface
{
    /** A payment was received */
    public function recorded(string $sourceType, string $paymentId): void;

    /** The amount, day, method or concept of a payment already recorded changed */
    public function changed(string $sourceType, string $paymentId): void;

    /**
     * A payment was annulled: deleted by hand, marked as not paid, or changed into something the
     * contract does not accept (0 €, another currency). It is the only sign of an annulment. Do not
     * send it when the money was received but its record goes for another reason (the payer's data was
     * erased).
     */
    public function withdrawn(string $sourceType, string $paymentId): void;
}
