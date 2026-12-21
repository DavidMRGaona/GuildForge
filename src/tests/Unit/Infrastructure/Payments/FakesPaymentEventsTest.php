<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Payments;

use App\Application\Payments\Services\PaymentPublisherInterface;
use App\Domain\Payments\PaymentNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\Payments\FakesPaymentEvents;
use Tests\TestCase;

/** What a module's test sees, inside the transaction RefreshDatabase wraps it in */
final class FakesPaymentEventsTest extends TestCase
{
    use FakesPaymentEvents;
    use RefreshDatabase;

    public function test_a_module_test_sees_each_payment_announced_once(): void
    {
        $publisher = $this->app->make(PaymentPublisherInterface::class);
        $this->fakePaymentEvents();

        DB::transaction(function () use ($publisher): void {
            $publisher->changed('memberships.fee', '1');
            DB::transaction(static fn () => $publisher->withdrawn('memberships.fee', '1'));
            $publisher->recorded('memberships.fee', '2');
            $this->assertNoPaymentAnnounced();
        });

        $this->assertPaymentAnnounced('memberships.fee', '1', PaymentNotice::Withdrawn);
        $this->assertPaymentAnnounced('memberships.fee', '2', PaymentNotice::Recorded);
        $this->assertPaymentNotAnnounced('memberships.fee', '3');
    }

    public function test_what_rolled_back_is_not_announced(): void
    {
        $this->fakePaymentEvents();
        $publisher = $this->app->make(PaymentPublisherInterface::class);

        try {
            DB::transaction(static function () use ($publisher): void {
                $publisher->withdrawn('memberships.fee', '1');

                throw new RuntimeException('It is undone.');
            });
        } catch (RuntimeException) {
            // Nothing happened
        }

        $this->assertNoPaymentAnnounced();
    }
}
