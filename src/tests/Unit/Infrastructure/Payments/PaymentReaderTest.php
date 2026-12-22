<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Payments;

use App\Application\Payments\Contracts\PaymentSourceInterface;
use App\Application\Payments\DTOs\PaymentDescriptionDTO;
use App\Application\Payments\DTOs\PaymentDTO;
use App\Application\Payments\DTOs\PaymentHistoryPageDTO;
use App\Application\Payments\DTOs\PaymentSourceSummaryDTO;
use App\Application\Payments\Enums\PaymentReadOutcome;
use App\Application\Payments\Services\PaymentReaderInterface;
use App\Domain\Payments\PaymentMethod;
use App\Infrastructure\Payments\PaymentReader;
use App\Infrastructure\Payments\PaymentSourceRegistry;
use Closure;
use Illuminate\Auth\GenericUser;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Payments\FakePaymentSource;
use Tests\TestCase;

final class PaymentReaderTest extends TestCase
{
    private const string FEE = 'memberships.fee';

    private const string SINCE = '2027-01-01';

    private const string UUID = '0195f3a2-7c1e-7d4b-9a8e-2f6c1b3d4e61';

    private PaymentSourceRegistry $registry;

    private Repository $cache;

    private int $bindings = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cache = new Repository(new ArrayStore);
        $this->registry = new PaymentSourceRegistry($this->app, $this->cache);
    }

    public function test_the_reader_is_bound_once_per_request_or_job(): void
    {
        $reader = $this->app->make(PaymentReaderInterface::class);

        $this->assertSame($reader, $this->app->make(PaymentReaderInterface::class));
        $this->app->forgetScopedInstances();
        $this->assertNotSame($reader, $this->app->make(PaymentReaderInterface::class));
    }

    public function test_a_payment_is_read(): void
    {
        $payment = $this->payment('1');
        $this->register(payment: static fn (string $id): ?PaymentDTO => $id === '1' ? $payment : null);

        $result = $this->reader()->payment(self::FEE, '1');

        $this->assertTrue($result->isRead());
        $this->assertSame($payment, $result->payment);
    }

    public function test_a_payment_the_source_does_not_hold_is_read_without_one(): void
    {
        $this->register();

        $result = $this->reader()->payment(self::FEE, '1');

        $this->assertSame(PaymentReadOutcome::Read, $result->outcome);
        $this->assertNull($result->payment);
    }

    public function test_an_id_no_payment_can_have_is_read_without_asking_the_source(): void
    {
        $this->register(payment: static fn () => throw new RuntimeException('asked'));

        $result = $this->reader()->payment(self::FEE, 'not an id');

        $this->assertTrue($result->isRead());
        $this->assertNull($result->payment);
    }

    public function test_the_source_is_asked_with_uuids_in_lower_case(): void
    {
        $this->register(payment: fn (string $id): ?PaymentDTO => $id === self::UUID ? $this->payment($id) : null);

        $this->assertNotNull($this->reader()->payment(self::FEE, strtoupper(self::UUID))->payment);
    }

    public function test_a_type_nobody_offers_is_missing(): void
    {
        $log = Log::spy();
        $reader = $this->reader();

        $this->assertSame(PaymentReadOutcome::Missing, $reader->payment(self::FEE, '1')->outcome);
        $this->assertSame(PaymentReadOutcome::Missing, $reader->history(self::FEE, self::SINCE, null, 10)->outcome);
        $this->assertSame(PaymentReadOutcome::Missing, $reader->describe(self::FEE, ['1'], null)->outcome);
        $log->shouldNotHaveReceived('warning');
    }

    public function test_a_type_two_sources_share_fails_rather_than_missing(): void
    {
        Log::spy();
        $this->register();
        $this->register();
        $reader = $this->reader();

        $this->assertSame(PaymentReadOutcome::Failed, $reader->payment(self::FEE, '1')->outcome);
        $this->assertSame(PaymentReadOutcome::Failed, $reader->history(self::FEE, self::SINCE, null, 10)->outcome);
        $this->assertSame(PaymentReadOutcome::Failed, $reader->describe(self::FEE, ['1'], null)->outcome);
    }

    public function test_a_source_that_cannot_be_built_fails_and_recovers_once_it_builds(): void
    {
        $builds = 0;
        $this->app->bind('recovering-payment-source', static function () use (&$builds): PaymentSourceInterface {
            if (++$builds === 1) {
                throw new RuntimeException('down');
            }

            return new class extends FakePaymentSource
            {
                public function type(): string
                {
                    return 'memberships.fee';
                }
            };
        });
        $this->registry->register('recovering-payment-source', 'memberships');
        Log::spy();
        $reader = $this->reader();

        $this->assertSame(PaymentReadOutcome::Failed, $reader->payment(self::FEE, '1')->outcome);
        $this->assertTrue($reader->payment(self::FEE, '1')->isRead());
    }

    public function test_a_source_that_throws_fails_and_is_warned_once_without_its_message(): void
    {
        $throws = static fn () => throw new RuntimeException('secret@example.test');
        $this->register(payment: $throws, history: $throws, describe: $throws);
        $log = Log::spy();

        foreach ([1, 2] as $request) {
            // A new reader per request, as in php-fpm, with the same cache
            $reader = $this->reader();
            $this->assertSame(PaymentReadOutcome::Failed, $reader->payment(self::FEE, '1')->outcome);
            $this->assertSame(PaymentReadOutcome::Failed, $reader->history(self::FEE, self::SINCE, null, 10)->outcome);
            $this->assertSame(PaymentReadOutcome::Failed, $reader->describe(self::FEE, ['1'], null)->outcome);
        }

        $log->shouldHaveReceived('warning')->times(3)->withArgs(
            static fn (string $message, array $context): bool => $context['exception'] === RuntimeException::class
                && $context['type'] === self::FEE
                && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'secret@example.test'),
        );
    }

    /** A failure is never taken for «there is no such payment» */
    public function test_a_payment_that_breaks_the_contract_fails(): void
    {
        $log = Log::spy();
        $this->register(payment: fn (string $id): PaymentDTO => $this->payment($id, amountCents: 0));

        $result = $this->reader()->payment(self::FEE, '1');

        $this->assertSame(PaymentReadOutcome::Failed, $result->outcome);
        $this->assertNull($result->payment);
        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['reason'] === 'invalid_payment_amount',
        );
    }

    public function test_another_payment_than_the_one_asked_for_fails(): void
    {
        Log::spy();
        $this->register(payment: fn (): PaymentDTO => $this->payment('2'));

        $this->assertSame(PaymentReadOutcome::Failed, $this->reader()->payment(self::FEE, '1')->outcome);
    }

    public function test_a_history_page_is_read_with_what_was_asked(): void
    {
        $asked = [];
        $payments = [$this->payment('1'), $this->payment('2')];
        $this->register(history: static function (string $since, ?string $cursor, int $limit) use (&$asked, $payments): PaymentHistoryPageDTO {
            $asked[] = [$since, $cursor, $limit];

            return new PaymentHistoryPageDTO($cursor === null ? $payments : [], $cursor === null ? 'next' : null);
        });
        $reader = $this->reader();

        $first = $reader->history(self::FEE, self::SINCE, null, 10);
        $this->assertTrue($first->isRead());
        $this->assertSame($payments, $first->payments);
        $this->assertSame('next', $first->nextCursor);
        $this->assertFalse($first->isLast());
        $this->assertSame([], $first->rejectedIds);
        $this->assertSame(0, $first->rejectedCount);

        $this->assertTrue($reader->history(self::FEE, self::SINCE, 'next', 9_999)->isLast());
        $reader->history(self::FEE, self::SINCE, 'next', 0);

        $this->assertSame([[self::SINCE, null, 10], [self::SINCE, 'next', PaymentHistoryPageDTO::MAX_LIMIT], [self::SINCE, 'next', 1]], $asked);
    }

    public function test_a_payment_that_breaks_the_contract_is_left_out_of_its_page_alone_and_told(): void
    {
        $log = Log::spy();
        $good = $this->payment('1');
        $this->register(history: fn (): PaymentHistoryPageDTO => new PaymentHistoryPageDTO([
            $good,
            $this->payment('2', amountCents: 0),
            $this->payment('3', currency: 'USD'),
            $this->payment('4', paidOn: '2026-12-31'),
            $this->payment('not an id'),
        ], 'next'));

        $result = $this->reader()->history(self::FEE, self::SINCE, null, 10);

        $this->assertTrue($result->isRead());
        $this->assertSame([$good], $result->payments);
        $this->assertSame('next', $result->nextCursor);
        $this->assertSame(['2', '3', '4'], $result->rejectedIds);
        $this->assertSame(4, $result->rejectedCount);

        foreach (['amount', 'currency', 'before_since', 'id'] as $reason) {
            $log->shouldHaveReceived('warning')->withArgs(
                static fn (string $message, array $context): bool => $context['reason'] === 'invalid_payment_'.$reason,
            )->once();
        }
    }

    /** The walk goes on: neither is the last page */
    public function test_a_page_with_a_cursor_and_nothing_to_give_is_not_the_last_one(): void
    {
        Log::spy();
        $this->register(history: fn (string $since, ?string $cursor): PaymentHistoryPageDTO => new PaymentHistoryPageDTO(
            $cursor === null ? [] : [$this->payment('1', amountCents: 0), $this->payment('2', currency: 'USD')],
            $cursor === null ? 'second' : 'third',
        ));
        $reader = $this->reader();

        $empty = $reader->history(self::FEE, self::SINCE, null, 10);
        $this->assertTrue($empty->isRead());
        $this->assertSame([], $empty->payments);
        $this->assertSame(0, $empty->rejectedCount);
        $this->assertSame('second', $empty->nextCursor);
        $this->assertFalse($empty->isLast());

        $rejected = $reader->history(self::FEE, self::SINCE, 'second', 10);
        $this->assertTrue($rejected->isRead());
        $this->assertSame([], $rejected->payments);
        $this->assertSame(['1', '2'], $rejected->rejectedIds);
        $this->assertSame('third', $rejected->nextCursor);
        $this->assertFalse($rejected->isLast());
    }

    /** The money was received: the payment stays, and the source is told to fix its concept */
    public function test_a_concept_with_an_email_is_read_and_warned_without_its_text(): void
    {
        $log = Log::spy();
        $payment = new PaymentDTO('1', 3000, '2027-01-15', PaymentMethod::Cash, 'Cuota de ana@example.test');
        $this->register(payment: static fn (): PaymentDTO => $payment, history: static fn (): PaymentHistoryPageDTO => new PaymentHistoryPageDTO([$payment], null));
        $reader = $this->reader();

        $this->assertSame($payment, $reader->payment(self::FEE, '1')->payment);
        $history = $reader->history(self::FEE, self::SINCE, null, 10);
        $this->assertSame([$payment], $history->payments);
        $this->assertSame(0, $history->rejectedCount);
        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['reason'] === 'contact_in_concept'
                && ! str_contains(json_encode([$message, $context], JSON_THROW_ON_ERROR), 'example.test'),
        );
    }

    /** Which of the two is true cannot be known */
    public function test_a_payment_that_comes_twice_in_a_page_is_left_out(): void
    {
        Log::spy();
        $this->register(history: fn (): PaymentHistoryPageDTO => new PaymentHistoryPageDTO([
            $this->payment(self::UUID, amountCents: 3000),
            $this->payment('1'),
            $this->payment(strtoupper(self::UUID), amountCents: 2000),
        ], null));

        $result = $this->reader()->history(self::FEE, self::SINCE, null, 10);

        $this->assertSame(['1'], array_map(static fn (PaymentDTO $payment): string => $payment->id, $result->payments));
        $this->assertSame([self::UUID], $result->rejectedIds);
        $this->assertSame(2, $result->rejectedCount);
    }

    public function test_a_page_longer_than_asked_or_pointing_back_to_itself_fails(): void
    {
        Log::spy();
        $this->register(history: fn (): PaymentHistoryPageDTO => new PaymentHistoryPageDTO([$this->payment('1'), $this->payment('2')], 'same'));
        $reader = $this->reader();

        $this->assertSame(PaymentReadOutcome::Failed, $reader->history(self::FEE, self::SINCE, null, 1)->outcome);

        $stuck = $reader->history(self::FEE, self::SINCE, 'same', 10);
        $this->assertSame(PaymentReadOutcome::Failed, $stuck->outcome);
        // Nobody may take a page that failed for the end of the walk
        $this->assertFalse($stuck->isLast());
    }

    public function test_a_history_since_something_that_is_not_a_day_fails_without_asking_the_source(): void
    {
        Log::spy();
        $asked = false;
        $this->register(history: static function () use (&$asked): PaymentHistoryPageDTO {
            $asked = true;

            return new PaymentHistoryPageDTO([], null);
        });

        $this->assertSame(PaymentReadOutcome::Failed, $this->reader()->history(self::FEE, '01/01/2027', null, 10)->outcome);
        $this->assertFalse($asked);
    }

    public function test_payments_are_described_for_the_person_viewing(): void
    {
        $viewer = new GenericUser(['id' => 1]);
        $this->register(describe: static fn (array $ids, ?Authenticatable $for): array => [
            '1' => $for === $viewer
                ? new PaymentDescriptionDTO('1', 'Ana Pérez', '/admin/socios/1')
                : new PaymentDescriptionDTO('1', 'Cuota de socio'),
        ]);
        $reader = $this->reader();

        $seen = $reader->describe(self::FEE, ['1', '2'], $viewer);
        $this->assertTrue($seen->isRead());
        $this->assertSame('Ana Pérez', $seen->find('1')?->title);
        $this->assertSame('/admin/socios/1', $seen->find('1')->url);
        $this->assertNull($seen->find('2'));

        $this->assertSame('Cuota de socio', $reader->describe(self::FEE, ['1'], null)->find('1')?->title);
    }

    public function test_descriptions_not_asked_for_or_malformed_are_dropped(): void
    {
        $log = Log::spy();
        $this->register(describe: static fn (): array => [
            '1' => new PaymentDescriptionDTO('1', 'Ana Pérez', 'javascript:alert(1)'),
            '2' => new PaymentDescriptionDTO('1', 'Luis'),
            '3' => 'Luis',
            '4' => new PaymentDescriptionDTO('4', 'luis@example.test'),
            '9' => new PaymentDescriptionDTO('9', 'Not asked for'),
        ]);

        $result = $this->reader()->describe(self::FEE, ['1', '2', '3', '4'], null);

        $this->assertTrue($result->isRead());
        $this->assertCount(1, $result->descriptions);
        $this->assertSame('Ana Pérez', $result->find('1')?->title);
        $this->assertNull($result->find('1')->url);
        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['reason'] === 'invalid_description'
                && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'example.test'),
        );
    }

    public function test_an_answer_with_nothing_well_formed_fails(): void
    {
        Log::spy();
        $this->register(describe: static fn (): array => [new PaymentDescriptionDTO('1', 'Ana Pérez')]);

        $this->assertSame(PaymentReadOutcome::Failed, $this->reader()->describe(self::FEE, ['1'], null)->outcome);
    }

    public function test_describing_nothing_asks_nobody(): void
    {
        $this->register(describe: static fn () => throw new RuntimeException('asked'));

        $result = $this->reader()->describe(self::FEE, ['not an id'], null);

        $this->assertTrue($result->isRead());
        $this->assertSame([], $result->descriptions);
    }

    public function test_the_sources_offered_are_listed_without_the_one_that_gives_no_label(): void
    {
        Log::spy();
        $this->register();
        $this->register(type: 'venue-bookings.booking', label: ' ');
        $this->register(type: 'event-registrations.registration', label: static fn () => throw new RuntimeException('down'));

        $this->assertEquals([new PaymentSourceSummaryDTO(self::FEE, 'Cuotas de socios', 'memberships')], $this->reader()->sources());
    }

    /**
     * @return iterable<string, array{Closure(PaymentReaderInterface): bool}>
     */
    public static function reads(): iterable
    {
        yield 'payment' => [static fn (PaymentReaderInterface $reader): bool => $reader->payment(self::FEE, '1')->isRead()];
        yield 'history' => [static fn (PaymentReaderInterface $reader): bool => $reader->history(self::FEE, self::SINCE, null, 10)->isRead()];
        yield 'describe' => [static fn (PaymentReaderInterface $reader): bool => $reader->describe(self::FEE, ['1'], null)->isRead()];
    }

    /**
     * @param  Closure(PaymentReaderInterface): bool  $read
     */
    #[DataProvider('reads')]
    public function test_a_source_whose_type_changed_since_it_was_registered_fails(Closure $read): void
    {
        Log::spy();
        $type = self::FEE;
        $this->register(type: static function () use (&$type): string {
            return $type;
        });
        $this->registry->all();
        $type = 'memberships.other';

        $this->assertFalse($read($this->reader()));
    }

    private function reader(): PaymentReaderInterface
    {
        return new PaymentReader($this->registry, $this->app, $this->cache);
    }

    private function payment(string $id, int $amountCents = 3000, string $paidOn = '2027-01-15', string $currency = 'EUR'): PaymentDTO
    {
        return new PaymentDTO($id, $amountCents, $paidOn, PaymentMethod::Cash, 'Cuota 2027', $currency);
    }

    private function register(
        string|Closure $type = self::FEE,
        string|Closure $label = 'Cuotas de socios',
        ?Closure $payment = null,
        ?Closure $history = null,
        ?Closure $describe = null,
    ): void {
        $id = 'reader-payment-source-'.(++$this->bindings);
        $this->app->bind($id, static fn (): PaymentSourceInterface => new class($type, $label, $payment, $history, $describe) extends FakePaymentSource
        {
            public function __construct(
                private readonly string|Closure $sourceType,
                private readonly string|Closure $sourceLabel,
                private readonly ?Closure $onPayment,
                private readonly ?Closure $onHistory,
                private readonly ?Closure $onDescribe,
            ) {}

            public function type(): string
            {
                return is_string($this->sourceType) ? $this->sourceType : ($this->sourceType)();
            }

            public function label(): string
            {
                return is_string($this->sourceLabel) ? $this->sourceLabel : ($this->sourceLabel)();
            }

            public function payment(string $paymentId): ?PaymentDTO
            {
                return $this->onPayment instanceof Closure ? ($this->onPayment)($paymentId) : parent::payment($paymentId);
            }

            public function history(string $since, ?string $cursor, int $limit): PaymentHistoryPageDTO
            {
                return $this->onHistory instanceof Closure ? ($this->onHistory)($since, $cursor, $limit) : parent::history($since, $cursor, $limit);
            }

            public function describe(array $paymentIds, ?Authenticatable $viewer): array
            {
                return $this->onDescribe instanceof Closure ? ($this->onDescribe)($paymentIds, $viewer) : parent::describe($paymentIds, $viewer);
            }
        });
        $this->registry->register($id, is_string($type) ? strstr($type, '.', true) ?: null : 'memberships');
    }
}
