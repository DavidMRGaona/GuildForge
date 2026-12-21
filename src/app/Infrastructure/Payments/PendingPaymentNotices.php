<?php

declare(strict_types=1);

namespace App\Infrastructure\Payments;

use App\Domain\Payments\PaymentNotice;
use WeakReference;

/**
 * Every notice about one payment in one outermost transaction (core#1024), shared by their commit
 * callbacks: the first that runs announces the strongest of those still alive, the rest find it done.
 * The notices are held weakly: one whose savepoint rolled back is gone with its callback.
 */
final class PendingPaymentNotices
{
    private bool $announced = false;

    /** @var list<WeakReference<PendingPaymentNotice>> */
    private array $notices = [];

    public function add(PendingPaymentNotice $notice): void
    {
        $this->notices[] = WeakReference::create($notice);
    }

    /** What to announce, the first time it is asked once the transaction commits; null afterwards */
    public function take(): ?PaymentNotice
    {
        if ($this->announced) {
            return null;
        }

        $this->announced = true;
        $alive = [];

        foreach ($this->notices as $reference) {
            $pending = $reference->get();

            if ($pending instanceof PendingPaymentNotice) {
                $alive[] = $pending->notice;
            }
        }

        return $alive === [] ? null : PaymentNotice::strongest($alive);
    }
}
