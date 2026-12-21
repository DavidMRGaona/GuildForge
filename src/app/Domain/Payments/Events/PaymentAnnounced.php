<?php

declare(strict_types=1);

namespace App\Domain\Payments\Events;

use App\Domain\Payments\PaymentNotice;

/**
 * «Something happened to this payment» (core#1024): it was recorded, changed or withdrawn. It carries
 * ids only; a listener asks the source, through PaymentReaderInterface, what is true now, also for a
 * withdrawal: queued listeners may run out of order, and a payment withdrawn may have been recorded
 * again since. Modules never dispatch it themselves: they call PaymentPublisherInterface, which
 * dispatches it once the change commits.
 */
final readonly class PaymentAnnounced
{
    public function __construct(
        public string $sourceType,
        public string $paymentId,
        public PaymentNotice $notice,
    ) {}
}
