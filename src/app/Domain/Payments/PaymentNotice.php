<?php

declare(strict_types=1);

namespace App\Domain\Payments;

/**
 * What a module says happened to one of its payments (core#1024). `Withdrawn` (it was annulled: deleted,
 * no longer paid, or it stopped being a payment the contract accepts) is the only sign of an annulment:
 * a payment its source stops returning without it is not annulled.
 */
enum PaymentNotice: string
{
    case Recorded = 'recorded';
    case Changed = 'changed';
    case Withdrawn = 'withdrawn';

    /**
     * The one that stands for several about the same payment, whatever their order: a withdrawal always
     * wins, so it is never lost behind another notice; otherwise that it is new wins over that it
     * changed. Whoever receives it asks the source what is true now, so a payment withdrawn and
     * recorded again in one change is found there.
     *
     * @param  non-empty-list<self>  $notices
     */
    public static function strongest(array $notices): self
    {
        foreach ([self::Withdrawn, self::Recorded] as $notice) {
            if (in_array($notice, $notices, true)) {
                return $notice;
            }
        }

        return self::Changed;
    }
}
