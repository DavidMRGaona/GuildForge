<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Payments;

use App\Domain\Payments\PaymentNotice;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PaymentNoticeTest extends TestCase
{
    /**
     * @return iterable<string, array{non-empty-list<PaymentNotice>, PaymentNotice}>
     */
    public static function noticesOfOnePayment(): iterable
    {
        yield 'only one' => [[PaymentNotice::Changed], PaymentNotice::Changed];
        yield 'recorded, then changed' => [[PaymentNotice::Recorded, PaymentNotice::Changed], PaymentNotice::Recorded];
        yield 'changed, then recorded' => [[PaymentNotice::Changed, PaymentNotice::Recorded], PaymentNotice::Recorded];
        yield 'changed, then withdrawn' => [[PaymentNotice::Changed, PaymentNotice::Withdrawn], PaymentNotice::Withdrawn];
        yield 'withdrawn, then changed' => [[PaymentNotice::Withdrawn, PaymentNotice::Changed], PaymentNotice::Withdrawn];
        yield 'recorded, then withdrawn' => [[PaymentNotice::Recorded, PaymentNotice::Withdrawn], PaymentNotice::Withdrawn];
        yield 'withdrawn, then recorded again' => [[PaymentNotice::Withdrawn, PaymentNotice::Recorded], PaymentNotice::Withdrawn];
        yield 'all three' => [[PaymentNotice::Recorded, PaymentNotice::Withdrawn, PaymentNotice::Changed], PaymentNotice::Withdrawn];
    }

    /**
     * @param  non-empty-list<PaymentNotice>  $notices
     */
    #[DataProvider('noticesOfOnePayment')]
    public function test_the_strongest_notice_stands_for_all_whatever_their_order(array $notices, PaymentNotice $expected): void
    {
        $this->assertSame($expected, PaymentNotice::strongest($notices));
    }
}
