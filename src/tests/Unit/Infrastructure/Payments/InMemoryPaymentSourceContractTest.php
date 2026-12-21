<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Payments;

use App\Application\Payments\Contracts\PaymentSourceInterface;
use App\Application\Payments\DTOs\PaymentDTO;
use App\Application\Payments\Enums\PaymentReadOutcome;
use App\Application\Payments\Services\PaymentReaderInterface;
use App\Domain\Payments\PaymentMethod;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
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
