<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Payments;

use App\Application\Payments\DTOs\PaymentDescriptionDTO;
use App\Application\Payments\DTOs\PaymentDTO;
use App\Application\Payments\DTOs\PaymentHistoryPageDTO;
use App\Domain\Payments\PaymentMethod;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PaymentDTOTest extends TestCase
{
    public function test_a_payment_keeps_what_the_contract_says(): void
    {
        $payment = new PaymentDTO('0195F3A2-7C1E-7D4B-9A8E-2F6C1B3D4E61', 3000, '2027-01-15', PaymentMethod::Cash, 'Cuota 2027');

        $this->assertNull($payment->invalidReason());
        $this->assertSame('0195f3a2-7c1e-7d4b-9a8e-2f6c1b3d4e61', $payment->id);
        $this->assertSame(3000, $payment->amountCents);
        $this->assertSame('EUR', $payment->currency);
        $this->assertSame('2027-01-15', $payment->paidOn);
        $this->assertSame(PaymentMethod::Cash, $payment->method);
        $this->assertSame('Cuota 2027', $payment->concept);
    }

    /**
     * @return iterable<string, array{PaymentDTO, string}>
     */
    public static function invalidPayments(): iterable
    {
        yield 'an id that is not stable' => [self::payment(id: 'Cuota de Ana'), 'id'];
        yield 'an empty id' => [self::payment(id: ''), 'id'];
        yield 'nothing paid' => [self::payment(amountCents: 0), 'amount'];
        yield 'a negative amount' => [self::payment(amountCents: -3000), 'amount'];
        yield 'another currency' => [self::payment(currency: 'USD'), 'currency'];
        yield 'the currency in lower case' => [self::payment(currency: 'eur'), 'currency'];
        yield 'an instant instead of a day' => [self::payment(paidOn: '2027-01-15 10:00:00'), 'day'];
        yield 'a day that does not exist' => [self::payment(paidOn: '2027-02-30'), 'day'];
        yield 'a day written another way' => [self::payment(paidOn: '15/01/2027'), 'day'];
        yield 'a trailing newline in the day' => [self::payment(paidOn: "2027-01-15\n"), 'day'];
        yield 'a blank concept' => [self::payment(concept: " \n\u{200B}"), 'concept'];
        yield 'a concept that is not UTF-8' => [self::payment(concept: "Cuota \xC3\x28"), 'concept'];
    }

    /** Building never throws, so one broken payment does not take its whole history page with it */
    #[DataProvider('invalidPayments')]
    public function test_a_payment_that_breaks_the_contract_says_why(PaymentDTO $payment, string $reason): void
    {
        $this->assertSame($reason, $payment->invalidReason());
    }

    public function test_the_concept_is_one_line_of_plain_text_cut_to_its_maximum(): void
    {
        $this->assertSame('Cuota 2027', self::payment(concept: "  Cuota\n\t2027\u{202E}\u{0007} ")->concept);

        $long = self::payment(concept: str_repeat('ñ', PaymentDTO::CONCEPT_MAX_LENGTH + 1))->concept;
        $this->assertSame(PaymentDTO::CONCEPT_MAX_LENGTH, mb_strlen($long));
        $this->assertStringEndsWith('…', $long);
    }

    /** Whether a payment may be dated tomorrow is the consumer's rule */
    public function test_a_future_day_is_valid(): void
    {
        $this->assertNull(self::payment(paidOn: '2999-12-31')->invalidReason());
    }

    public function test_a_history_page_holds_payments_and_a_usable_cursor(): void
    {
        $page = new PaymentHistoryPageDTO([self::payment(amountCents: 0)], 'next');

        $this->assertCount(1, $page->payments);
        $this->assertFalse($page->isLast());
        $this->assertTrue((new PaymentHistoryPageDTO([], null))->isLast());
    }

    /**
     * @return iterable<string, array{array<mixed>, ?string}>
     */
    public static function invalidPages(): iterable
    {
        yield 'something else' => [['Cuota 2027'], null];
        yield 'a map' => [['a' => self::payment()], null];
        yield 'an empty cursor' => [[], ''];
        yield 'a cursor too long' => [[], str_repeat('a', PaymentHistoryPageDTO::MAX_CURSOR_LENGTH + 1)];
    }

    /**
     * @param  array<mixed>  $payments
     */
    #[DataProvider('invalidPages')]
    public function test_a_malformed_page_is_refused(array $payments, ?string $cursor): void
    {
        $this->expectException(InvalidArgumentException::class);

        // @phpstan-ignore argument.type (a module may pass anything)
        new PaymentHistoryPageDTO($payments, $cursor);
    }

    public function test_a_description_keeps_a_one_line_title(): void
    {
        $description = new PaymentDescriptionDTO('0195F3A2-7C1E-7D4B-9A8E-2F6C1B3D4E61', "Ana\nPérez ", '/admin/socios/1');

        $this->assertNull($description->invalidReason());
        $this->assertSame('0195f3a2-7c1e-7d4b-9a8e-2f6c1b3d4e61', $description->paymentId);
        $this->assertSame('Ana Pérez', $description->title);
        $this->assertSame('/admin/socios/1', $description->url);
    }

    public function test_a_description_without_title_or_with_an_email_is_invalid(): void
    {
        $this->assertSame('id', (new PaymentDescriptionDTO('not an id', 'Ana'))->invalidReason());
        $this->assertSame('title', (new PaymentDescriptionDTO('1', '  '))->invalidReason());
        $this->assertSame('contact', (new PaymentDescriptionDTO('1', 'Ana <ana@example.test>'))->invalidReason());
        $this->assertNull((new PaymentDescriptionDTO('1', 'Ana @ana'))->invalidReason());
    }

    private static function payment(
        string $id = '1',
        int $amountCents = 3000,
        string $paidOn = '2027-01-15',
        string $concept = 'Cuota 2027',
        string $currency = 'EUR',
    ): PaymentDTO {
        return new PaymentDTO($id, $amountCents, $paidOn, PaymentMethod::BankTransfer, $concept, $currency);
    }
}
