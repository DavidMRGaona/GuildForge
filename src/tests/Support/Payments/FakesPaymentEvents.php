<?php

declare(strict_types=1);

namespace Tests\Support\Payments;

use App\Domain\Payments\Events\PaymentAnnounced;
use App\Domain\Payments\PaymentNotice;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Testing\Fakes\EventFake;

/**
 * Watching what a module announces about its payments (core#1024): call fakePaymentEvents() before the
 * change, and check the notice that goes out once it commits.
 */
trait FakesPaymentEvents
{
    protected function fakePaymentEvents(): void
    {
        Event::fake([PaymentAnnounced::class]);
    }

    /** That the payment was announced exactly once, and as this */
    protected function assertPaymentAnnounced(string $sourceType, string $paymentId, PaymentNotice $notice): void
    {
        $this->assertSame(
            [$notice],
            $this->announcedPaymentNotices($sourceType, $paymentId),
            "Expected {$sourceType} {$paymentId} to be announced once, as {$notice->value}.",
        );
    }

    protected function assertPaymentNotAnnounced(string $sourceType, string $paymentId): void
    {
        $this->assertSame([], $this->announcedPaymentNotices($sourceType, $paymentId));
    }

    protected function assertNoPaymentAnnounced(): void
    {
        Event::assertNotDispatched(PaymentAnnounced::class);
    }

    /**
     * @return list<PaymentNotice> in the order they went out
     */
    protected function announcedPaymentNotices(string $sourceType, string $paymentId): array
    {
        $fake = Event::getFacadeRoot();
        $this->assertInstanceOf(EventFake::class, $fake, 'Start with fakePaymentEvents().');

        $dispatched = $fake->dispatched(
            PaymentAnnounced::class,
            static fn (PaymentAnnounced $event): bool => $event->sourceType === $sourceType && $event->paymentId === $paymentId,
        )->all();

        return array_values(array_map(static fn (array $arguments): PaymentNotice => $arguments[0]->notice, $dispatched));
    }
}
