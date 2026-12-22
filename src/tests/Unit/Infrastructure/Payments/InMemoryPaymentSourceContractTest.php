<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Payments;

use App\Application\Payments\Contracts\PaymentSourceInterface;
use App\Application\Payments\DTOs\PaymentDTO;
use App\Application\Payments\Enums\PaymentReadOutcome;
use App\Application\Payments\Services\PaymentPublisherInterface;
use App\Application\Payments\Services\PaymentReaderInterface;
use App\Domain\Payments\Events\PaymentAnnounced;
use App\Domain\Payments\PaymentMethod;
use App\Domain\Payments\PaymentNotice;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Support\Payments\InMemoryPaymentSource;
use Tests\Support\Payments\PaymentSourceContractTests;
use Tests\TestCase;

/** The contract checks module sources run, against a source that keeps it */
final class InMemoryPaymentSourceContractTest extends TestCase
{
    use PaymentSourceContractTests;

    protected function setUp(): void
    {
        parent::setUp();

        InMemoryPaymentSource::install($this->app);
        InMemoryPaymentSource::letSeePayers($this->viewerWhoSeesPayers());
    }

    public function test_a_consumer_s_test_can_break_it_down_and_repair_it(): void
    {
        $id = $this->createPayment();
        $reader = $this->app->make(PaymentReaderInterface::class);

        InMemoryPaymentSource::breakDown();
        $this->assertSame(PaymentReadOutcome::Failed, $reader->payment(InMemoryPaymentSource::TYPE, $id)->outcome);

        InMemoryPaymentSource::repair();
        $this->assertNotNull($reader->payment(InMemoryPaymentSource::TYPE, $id)->payment);

        InMemoryPaymentSource::remove($id);
        $gone = $reader->payment(InMemoryPaymentSource::TYPE, $id);
        $this->assertTrue($gone->isRead());
        $this->assertNull($gone->payment);
    }

    /** The publisher and the reader together, as a consumer meets them */
    public function test_a_listener_of_a_withdrawal_reads_that_the_payment_is_gone_once_the_change_commits(): void
    {
        $kept = $this->createPayment();
        $annulled = $this->createPayment();
        $heard = [];
        Event::listen(PaymentAnnounced::class, function (PaymentAnnounced $event) use (&$heard): void {
            $result = $this->app->make(PaymentReaderInterface::class)->payment($event->sourceType, $event->paymentId);
            $heard[] = [$event->paymentId, $event->notice, $result->outcome, $result->payment?->id];
        });

        DB::transaction(function () use ($kept, $annulled, &$heard): void {
            $publisher = $this->app->make(PaymentPublisherInterface::class);
            $publisher->changed(InMemoryPaymentSource::TYPE, $annulled);
            $this->annulPayment($annulled);
            // Annulled and recorded again: the source says it exists
            $publisher->withdrawn(InMemoryPaymentSource::TYPE, $kept);
            $publisher->recorded(InMemoryPaymentSource::TYPE, $kept);
            $this->assertSame([], $heard);
        });

        $this->assertSame([
            [$annulled, PaymentNotice::Withdrawn, PaymentReadOutcome::Read, null],
            [$kept, PaymentNotice::Withdrawn, PaymentReadOutcome::Read, $kept],
        ], $heard);
    }

    protected function paymentSource(): PaymentSourceInterface
    {
        return $this->app->make(InMemoryPaymentSource::class);
    }

    protected function paymentSourceOwner(): string
    {
        return 'core';
    }

    protected function createPayment(): string
    {
        $id = (string) Str::uuid7();
        InMemoryPaymentSource::put(new PaymentDTO($id, 3000, '2027-01-15', PaymentMethod::Cash, 'Cuota 2027'), 'Ana Pérez');

        return $id;
    }

    protected function createRecordsThatAreNoPayment(): array
    {
        $ids = [(string) Str::uuid7(), (string) Str::uuid7()];
        array_walk($ids, static fn (string $id) => InMemoryPaymentSource::putUnpaid($id));

        return $ids;
    }

    protected function annulPayment(string $paymentId): void
    {
        InMemoryPaymentSource::remove($paymentId);
        $this->app->make(PaymentPublisherInterface::class)->withdrawn(InMemoryPaymentSource::TYPE, $paymentId);
    }

    protected function payerName(string $paymentId): string
    {
        return 'Ana Pérez';
    }

    protected function payerContactDetails(string $paymentId): array
    {
        return ['ana@example.test', '600000000'];
    }

    protected function viewerWhoSeesPayers(): Authenticatable
    {
        return new GenericUser(['id' => 1]);
    }
}
