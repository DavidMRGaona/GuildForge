<?php

declare(strict_types=1);

namespace Tests\Support\Payments;

use App\Application\Payments\Contracts\PaymentSourceInterface;
use App\Application\Payments\DTOs\PaymentDescriptionDTO;
use App\Application\Payments\DTOs\PaymentDTO;
use App\Application\Payments\Services\PaymentReaderInterface;
use App\Application\Payments\Services\PaymentSourceRegistryInterface;
use App\Domain\Payments\PaymentNotice;
use App\Domain\Payments\ValueObjects\PaymentSourceType;
use App\Domain\SiteBlocks\LinkTargetRule;
use DateTimeImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Str;
use Throwable;

/**
 * What every payment source must do (core#1024). Extend PaymentSourceTestCase, which enables the module
 * before each test, and say how to build the source, a payment and who may see its payer:
 *
 *     final class FeePaymentSourceTest extends PaymentSourceTestCase
 *     {
 *         protected ?string $moduleName = 'memberships';
 *
 *         protected function paymentSource(): PaymentSourceInterface
 *         {
 *             return $this->app->make(FeePaymentSource::class);
 *         }
 *
 *         protected function createPayment(): string
 *         {
 *             return $this->paidFeeOf($this->member)->id;
 *         }
 *
 *         protected function createRecordsThatAreNoPayment(): array
 *         {
 *             return [
 *                 $this->unpaidFeeOf($this->member)->id,
 *                 $this->paidFeeOf($this->member, amountCents: 0)->id,
 *                 $this->paidFeeOf($this->member, currency: 'USD')->id,
 *             ];
 *         }
 *
 *         protected function annulPayment(string $paymentId): void
 *         {
 *             $this->app->make(MembershipFeeServiceInterface::class)->delete($paymentId);
 *         }
 *
 *         protected function payerName(string $paymentId): string
 *         {
 *             return $this->member->name;
 *         }
 *
 *         protected function payerContactDetails(string $paymentId): array
 *         {
 *             return [$this->member->email, $this->member->phone];
 *         }
 *
 *         protected function viewerWhoSeesPayers(): Authenticatable
 *         {
 *             return $this->userWith('memberships:members.view_any');
 *         }
 *     }
 *
 * A test with another base class uses this trait directly, implements paymentSourceOwner() and boots
 * the module first. The test methods start with `test_payment_` so they never clash with the class's own.
 */
trait PaymentSourceContractTests
{
    use FakesPaymentEvents;

    /** The source under test, built from the container as the core builds it */
    abstract protected function paymentSource(): PaymentSourceInterface;

    /** The module that registers the source (`core` for the core's own) */
    abstract protected function paymentSourceOwner(): string;

    /** Creates a payment the source offers and returns its id */
    abstract protected function createPayment(): string;

    /**
     * Creates one record of each kind the module can keep and the source must not offer (not paid, of
     * 0 €, in another currency) and returns their ids; empty only when it keeps nothing but payments
     *
     * @return list<string>
     */
    abstract protected function createRecordsThatAreNoPayment(): array;

    /** Annuls a payment through the module's own code, which has to announce it as withdrawn */
    abstract protected function annulPayment(string $paymentId): void;

    /** The name describe() gives of who paid it, to somebody who may see it */
    abstract protected function payerName(string $paymentId): string;

    /**
     * The payer's email, phone, address… as stored: what nobody may ever get from the source
     *
     * @return non-empty-list<string>
     */
    abstract protected function payerContactDetails(string $paymentId): array;

    /** Somebody the module lets see who paid */
    abstract protected function viewerWhoSeesPayers(): Authenticatable;

    /** An id no payment has; override it when the source's ids are not UUIDs */
    protected function unknownPaymentId(): string
    {
        return (string) Str::uuid();
    }

    public function test_payment_source_type_belongs_to_its_owner(): void
    {
        $source = $this->paymentSource();
        $type = PaymentSourceType::tryFrom($source->type());

        $this->assertInstanceOf(PaymentSourceType::class, $type, 'The type must be `<module>.<thing>`.');
        $this->assertSame($this->paymentSourceOwner(), $type->owner(), 'The type must start with the module that registers it.');
        $this->assertNotSame('', trim($source->label()), 'The source needs a label.');
    }

    public function test_payment_source_is_registered_and_read_by_the_core(): void
    {
        $type = $this->paymentSource()->type();
        $this->assertNotNull($this->app->make(PaymentSourceRegistryInterface::class)->find($type), 'Return the class from registerPaymentSources().');

        $id = $this->createPayment();
        $reader = $this->app->make(PaymentReaderInterface::class);

        $this->assertSame($id, $reader->payment($type, $id)->payment?->id, 'The core could not read the payment: see the warning in the log.');
        $history = $reader->history($type, '1970-01-01', null, 10);
        $this->assertTrue($history->isRead(), 'The core could not read its history: see the warning in the log.');
        $this->assertSame(0, $history->rejectedCount, 'The core refused a payment of its history: see the warning in the log.');
    }

    public function test_payment_that_does_not_exist_is_null(): void
    {
        $this->assertNull($this->paymentSource()->payment($this->unknownPaymentId()));
    }

    /** Offering one would enter in a book money nobody received, or refuse it for ever as a broken payment */
    public function test_payment_source_leaves_out_what_is_no_payment(): void
    {
        $ids = $this->createRecordsThatAreNoPayment();
        $history = $this->walkPaymentHistory('1970-01-01');

        foreach ($ids as $id) {
            $this->assertNull($this->paymentSource()->payment($id), "The record '{$id}' is no payment.");
            $this->assertArrayNotHasKey($id, $history, "The history lists the record '{$id}', which is no payment.");
        }

        $this->addToAssertionCount(1);
    }

    public function test_payment_annulled_is_announced_as_withdrawn_and_no_longer_offered(): void
    {
        $id = $this->createPayment();
        $this->fakePaymentEvents();

        $this->annulPayment($id);

        $this->assertPaymentAnnounced($this->paymentSource()->type(), $id, PaymentNotice::Withdrawn);
        $this->assertNull($this->paymentSource()->payment($id), 'A payment annulled is no payment.');
        $this->assertArrayNotHasKey($id, $this->walkPaymentHistory('1970-01-01'), 'The history lists a payment annulled.');
    }

    public function test_payment_keeps_the_contract_and_never_says_who_paid(): void
    {
        $id = $this->createPayment();
        $payment = $this->existingPayment($id);

        $this->assertSame($id, $payment->id);
        $this->assertNull($payment->invalidReason(), 'The payment breaks the contract.');
        $this->assertTellsNothingOf([$this->payerName($id), ...$this->payerContactDetails($id)], $payment->concept);
    }

    /** They run in queued jobs, where nobody is signed in */
    public function test_payment_and_history_are_the_same_whoever_is_signed_in(): void
    {
        $id = $this->createPayment();
        $asGuest = [$this->existingPayment($id), $this->walkPaymentHistory('1970-01-01')];

        $this->actingAs($this->viewerWhoSeesPayers());

        $this->assertEquals($asGuest, [$this->existingPayment($id), $this->walkPaymentHistory('1970-01-01')]);
    }

    public function test_payment_history_walks_to_the_end_without_repeats(): void
    {
        $created = [$this->createPayment(), $this->createPayment(), $this->createPayment()];
        $payments = $this->walkPaymentHistory('1970-01-01');

        foreach ($payments as $id => $payment) {
            $this->assertEquals($this->paymentSource()->payment((string) $id), $payment, "History and payment() disagree on '{$id}'.");
        }

        foreach ($created as $id) {
            $this->assertArrayHasKey($id, $payments, "Payment '{$id}' exists but the history does not list it.");
        }
    }

    /** A cursor that is an offset would skip one: what is left moves up when a payment already read goes */
    public function test_payment_history_skips_nothing_when_a_payment_already_read_goes(): void
    {
        $this->createPayment();
        $this->createPayment();
        $this->createPayment();
        $expected = array_keys($this->walkPaymentHistory('1970-01-01'));

        $first = $this->paymentSource()->history('1970-01-01', null, 1);
        $this->assertCount(1, $first->payments, 'The first page of several payments holds one when one is asked for.');
        $this->assertNotNull($first->nextCursor);
        $this->annulPayment($first->payments[0]->id);

        $rest = array_keys($this->walkPaymentHistory('1970-01-01', $first->nextCursor));
        $this->assertSame(array_slice($expected, 1), $rest, 'The cursor must follow a payment, never be an offset.');
    }

    public function test_payment_history_starts_on_the_day_asked_for_included(): void
    {
        $id = $this->createPayment();
        $day = $this->existingPayment($id)->paidOn;
        $nextDay = (new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');

        $this->assertArrayHasKey($id, $this->walkPaymentHistory($day), 'A payment of the day asked for is part of the history.');
        $this->assertArrayNotHasKey($id, $this->walkPaymentHistory($nextDay), 'A payment older than the day asked for is not.');
    }

    /** Starting again from the first page would make a walk go round forever */
    public function test_payment_history_throws_on_a_cursor_it_cannot_read(): void
    {
        $this->createPayment();

        try {
            $this->paymentSource()->history('1970-01-01', '¿?', 2);
        } catch (Throwable) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('history() must throw on a cursor it cannot read.');
    }

    public function test_payment_describe_names_the_payer_only_to_who_may_see_it(): void
    {
        $id = $this->createPayment();
        $name = $this->payerName($id);

        $seen = $this->describedPayment($id, $this->viewerWhoSeesPayers());
        $this->assertStringContainsString($name, $seen->title, 'Whoever may see the payer gets the name.');
        $this->assertTellsNothingOf($this->payerContactDetails($id), $seen->title.' '.$seen->url);

        if ($seen->url !== null) {
            $this->assertNotNull(LinkTargetRule::normalize($seen->url, allowInsecure: true), 'A link is a path of the site or an https address.');
        }

        $guest = $this->describedPayment($id, null);
        $this->assertTellsNothingOf([$name, ...$this->payerContactDetails($id)], $guest->title);
        $this->assertNull($guest->url, 'Whoever may not see the payer gets no link.');
    }

    public function test_payment_describe_answers_only_for_the_payments_asked(): void
    {
        $id = $this->createPayment();
        $this->createPayment();

        $described = $this->paymentSource()->describe([$id, $this->unknownPaymentId()], $this->viewerWhoSeesPayers());

        // A numeric id comes back as an int key: PHP turns it into one
        $this->assertSame([$id], array_map(strval(...), array_keys($described)));
    }

    private function existingPayment(string $id): PaymentDTO
    {
        $payment = $this->paymentSource()->payment($id);
        $this->assertInstanceOf(PaymentDTO::class, $payment, "The source does not return the payment '{$id}' just created.");

        return $payment;
    }

    private function describedPayment(string $id, ?Authenticatable $viewer): PaymentDescriptionDTO
    {
        $described = $this->paymentSource()->describe([$id], $viewer);
        $this->assertArrayHasKey($id, $described, 'A payment that exists is described to everybody, without the payer when they may not see it.');
        $this->assertSame($id, $described[$id]->paymentId);
        $this->assertNull($described[$id]->invalidReason(), 'The description breaks the contract.');

        return $described[$id];
    }

    /**
     * @return array<string, PaymentDTO> by payment id
     */
    private function walkPaymentHistory(string $since, ?string $cursor = null): array
    {
        $source = $this->paymentSource();
        $payments = [];
        $pages = 0;

        do {
            $page = $source->history($since, $cursor, 2);
            $this->assertLessThanOrEqual(2, count($page->payments), 'A page holds at most the limit asked.');
            $this->assertNotSame($cursor ?? '', $page->nextCursor, 'A page must never point back to itself.');

            foreach ($page->payments as $payment) {
                $this->assertArrayNotHasKey($payment->id, $payments, "Payment '{$payment->id}' came twice.");
                $this->assertGreaterThanOrEqual($since, $payment->paidOn, "Payment '{$payment->id}' is older than the day asked for.");
                $payments[$payment->id] = $payment;
            }

            $cursor = $page->nextCursor;
            $this->assertLessThan(10_000, ++$pages, 'The history never ends.');
        } while ($cursor !== null);

        return $payments;
    }

    /**
     * @param  list<string>  $personalData
     */
    private function assertTellsNothingOf(array $personalData, string $text): void
    {
        foreach ($personalData as $value) {
            $this->assertNotSame('', trim($value), 'Give the payer a name and contact details, so the test can look for them.');
            $this->assertStringNotContainsStringIgnoringCase($value, $text, 'The source tells something about the payer that it must not.');
        }
    }
}
