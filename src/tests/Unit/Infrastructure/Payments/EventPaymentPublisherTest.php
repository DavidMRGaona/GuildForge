<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Payments;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Payments\Services\PaymentPublisherInterface;
use App\Domain\Payments\Events\PaymentAnnounced;
use App\Domain\Payments\PaymentNotice;
use App\Infrastructure\Impersonation\SafetyNet\ImpersonationSafetyNet;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use RuntimeException;
use Tests\TestCase;

final class EventPaymentPublisherTest extends TestCase
{
    private const string FEE = 'memberships.fee';

    /** @var list<string> What was announced, in order: `<notice> <type> <id>` */
    private array $announced = [];

    public function test_each_notice_is_announced_once_the_transaction_commits(): void
    {
        $publisher = $this->publisher();

        DB::transaction(function () use ($publisher): void {
            $publisher->recorded(self::FEE, '1');
            $publisher->changed(self::FEE, '2');
            $publisher->withdrawn(self::FEE, '3');

            $this->assertSame([], $this->announced);
        });

        $this->assertSame(['recorded memberships.fee 1', 'changed memberships.fee 2', 'withdrawn memberships.fee 3'], $this->announced);
    }

    public function test_outside_a_transaction_each_notice_is_announced_at_once(): void
    {
        $publisher = $this->publisher();

        $publisher->changed(self::FEE, '1');
        $this->assertSame(['changed memberships.fee 1'], $this->announced);

        $publisher->withdrawn(self::FEE, '1');
        $this->assertSame(['changed memberships.fee 1', 'withdrawn memberships.fee 1'], $this->announced);
    }

    /**
     * @return iterable<string, array{Closure(PaymentPublisherInterface): void, PaymentNotice}>
     */
    public static function severalNotices(): iterable
    {
        yield 'changed twice' => [static function (PaymentPublisherInterface $publisher): void {
            $publisher->changed(self::FEE, '1');
            $publisher->changed(self::FEE, '1');
        }, PaymentNotice::Changed];
        yield 'recorded, then changed' => [static function (PaymentPublisherInterface $publisher): void {
            $publisher->recorded(self::FEE, '1');
            $publisher->changed(self::FEE, '1');
        }, PaymentNotice::Recorded];
        yield 'changed, then withdrawn' => [static function (PaymentPublisherInterface $publisher): void {
            $publisher->changed(self::FEE, '1');
            $publisher->withdrawn(self::FEE, '1');
        }, PaymentNotice::Withdrawn];
        yield 'withdrawn, then changed' => [static function (PaymentPublisherInterface $publisher): void {
            $publisher->withdrawn(self::FEE, '1');
            $publisher->changed(self::FEE, '1');
        }, PaymentNotice::Withdrawn];
        yield 'recorded, then withdrawn' => [static function (PaymentPublisherInterface $publisher): void {
            $publisher->recorded(self::FEE, '1');
            $publisher->withdrawn(self::FEE, '1');
        }, PaymentNotice::Withdrawn];
        yield 'withdrawn, then recorded again' => [static function (PaymentPublisherInterface $publisher): void {
            $publisher->withdrawn(self::FEE, '1');
            $publisher->recorded(self::FEE, '1');
        }, PaymentNotice::Withdrawn];
        yield 'withdrawn inside a savepoint' => [static function (PaymentPublisherInterface $publisher): void {
            $publisher->changed(self::FEE, '1');
            DB::transaction(static fn () => $publisher->withdrawn(self::FEE, '1'));
            $publisher->changed(self::FEE, '1');
        }, PaymentNotice::Withdrawn];
        yield 'withdrawn after a savepoint' => [static function (PaymentPublisherInterface $publisher): void {
            DB::transaction(static fn () => $publisher->changed(self::FEE, '1'));
            $publisher->withdrawn(self::FEE, '1');
        }, PaymentNotice::Withdrawn];
        yield 'withdrawn two savepoints deep' => [static function (PaymentPublisherInterface $publisher): void {
            $publisher->recorded(self::FEE, '1');
            DB::transaction(static fn () => DB::transaction(static fn () => $publisher->withdrawn(self::FEE, '1')));
        }, PaymentNotice::Withdrawn];
    }

    /**
     * @param  Closure(PaymentPublisherInterface): void  $change
     */
    #[DataProvider('severalNotices')]
    public function test_several_notices_of_one_payment_in_one_transaction_are_one_and_a_withdrawal_always_wins(Closure $change, PaymentNotice $expected): void
    {
        $publisher = $this->publisher();

        DB::transaction(static fn () => $change($publisher));

        $this->assertSame([$expected->value.' memberships.fee 1'], $this->announced);
    }

    public function test_a_notice_of_a_savepoint_that_rolled_back_does_not_count(): void
    {
        $publisher = $this->publisher();

        DB::transaction(function () use ($publisher): void {
            $publisher->changed(self::FEE, '1');
            $this->rollingBack(static fn () => $publisher->withdrawn(self::FEE, '1'));
        });

        $this->assertSame(['changed memberships.fee 1'], $this->announced);
    }

    public function test_a_notice_of_a_savepoint_inside_one_that_rolled_back_does_not_count(): void
    {
        $publisher = $this->publisher();

        DB::transaction(function () use ($publisher): void {
            $publisher->changed(self::FEE, '1');
            $this->rollingBack(static fn () => DB::transaction(static fn () => $publisher->withdrawn(self::FEE, '1')));
        });

        $this->assertSame(['changed memberships.fee 1'], $this->announced);
    }

    public function test_a_withdrawal_survives_the_savepoint_that_rolled_back_beside_it(): void
    {
        $publisher = $this->publisher();

        DB::transaction(function () use ($publisher): void {
            $this->rollingBack(static fn () => $publisher->withdrawn(self::FEE, '1'));
            $publisher->withdrawn(self::FEE, '1');
            $this->rollingBack(static fn () => $publisher->changed(self::FEE, '1'));
        });

        $this->assertSame(['withdrawn memberships.fee 1'], $this->announced);
    }

    public function test_nothing_is_announced_when_the_transaction_rolls_back_and_the_next_one_starts_clean(): void
    {
        $publisher = $this->publisher();

        $this->rollingBack(static fn () => $publisher->withdrawn(self::FEE, '1'));
        $this->assertSame([], $this->announced);

        DB::transaction(static fn () => $publisher->changed(self::FEE, '1'));
        $this->assertSame(['changed memberships.fee 1'], $this->announced);
    }

    public function test_two_transactions_announce_a_payment_twice(): void
    {
        $publisher = $this->publisher();

        DB::transaction(static fn () => $publisher->withdrawn(self::FEE, '1'));
        DB::transaction(static fn () => $publisher->recorded(self::FEE, '1'));

        $this->assertSame(['withdrawn memberships.fee 1', 'recorded memberships.fee 1'], $this->announced);
    }

    public function test_payments_are_told_apart_by_type_and_id_with_uuids_in_lower_case(): void
    {
        $publisher = $this->publisher();

        DB::transaction(static function () use ($publisher): void {
            $publisher->recorded(self::FEE, '0195F3A2-7C1E-7D4B-9A8E-2F6C1B3D4E61');
            $publisher->withdrawn(self::FEE, '0195f3a2-7c1e-7d4b-9a8e-2f6c1b3d4e61');
            $publisher->changed('venue-bookings.booking', '0195f3a2-7c1e-7d4b-9a8e-2f6c1b3d4e61');
        });

        $this->assertSame([
            'withdrawn memberships.fee 0195f3a2-7c1e-7d4b-9a8e-2f6c1b3d4e61',
            'changed venue-bookings.booking 0195f3a2-7c1e-7d4b-9a8e-2f6c1b3d4e61',
        ], $this->announced);
    }

    public function test_what_a_listener_publishes_in_its_own_transaction_is_announced_too(): void
    {
        $publisher = $this->publisher();
        $again = true;
        Event::listen(PaymentAnnounced::class, static function () use ($publisher, &$again): void {
            if ($again) {
                $again = false;
                DB::transaction(static fn () => $publisher->withdrawn(self::FEE, '1'));
            }
        });

        DB::transaction(static fn () => $publisher->changed(self::FEE, '1'));

        $this->assertSame(['changed memberships.fee 1', 'withdrawn memberships.fee 1'], $this->announced);
    }

    public function test_nothing_is_announced_while_impersonating(): void
    {
        $impersonation = Mockery::mock(ImpersonationContextInterface::class);
        $impersonation->allows('isActive')->andReturn(true);
        $this->app->instance(ImpersonationContextInterface::class, $impersonation);

        $this->publisher()->withdrawn(self::FEE, '1');

        $this->assertSame([], $this->announced);
    }

    public function test_nothing_is_announced_inside_the_impersonation_safety_net(): void
    {
        // Engaged by hand: engaging it for real would neutralise this test's mail, queue and disks
        (new ReflectionProperty(ImpersonationSafetyNet::class, 'engaged'))->setValue($this->app->make(ImpersonationSafetyNet::class), true);

        $this->publisher()->recorded(self::FEE, '1');

        $this->assertSame([], $this->announced);
    }

    public function test_an_invalid_type_or_id_is_dropped_with_a_warning_once(): void
    {
        $log = Log::spy();
        $publisher = $this->publisher();

        $publisher->recorded('Not a type', '7');
        $publisher->recorded('Not a type', '8');
        $publisher->changed(self::FEE, 'not an id');

        $this->assertSame([], $this->announced);
        $log->shouldHaveReceived('warning')->twice();
    }

    /** An annulment that goes nowhere always leaves a trace, never the id when it is not one */
    public function test_every_withdrawal_with_an_invalid_type_or_id_is_logged(): void
    {
        $log = Log::spy();
        $publisher = $this->publisher();

        $publisher->withdrawn('Not a type', '7');
        $publisher->withdrawn('Not a type', '7');
        $publisher->withdrawn(self::FEE, 'ana@example.test');

        $this->assertSame([], $this->announced);
        $log->shouldHaveReceived('error')->withArgs(static fn (string $message, array $context): bool => $context === [
            'type' => null,
            'payment_id' => '7',
            'notice' => 'withdrawn',
            'reason' => 'invalid_type',
        ])->twice();
        $log->shouldHaveReceived('error')->withArgs(static fn (string $message, array $context): bool => $context === [
            'type' => self::FEE,
            'payment_id' => null,
            'notice' => 'withdrawn',
            'reason' => 'invalid_id',
        ])->once();
        $log->shouldNotHaveReceived('warning');
    }

    public function test_a_listener_that_throws_never_breaks_the_change_and_is_warned_once(): void
    {
        $log = Log::spy();
        $publisher = $this->publisher();
        Event::listen(PaymentAnnounced::class, static fn () => throw new RuntimeException('secret@example.test'));

        $publisher->changed(self::FEE, '1');
        $publisher->changed(self::FEE, '2');

        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['exception'] === RuntimeException::class
                && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'secret@example.test'),
        );
    }

    /** No recalculation brings a withdrawal back, so each one lost is told, with its id */
    public function test_every_withdrawal_that_could_not_be_announced_is_logged_with_its_id(): void
    {
        $log = Log::spy();
        $publisher = $this->publisher();
        Event::listen(PaymentAnnounced::class, static fn () => throw new RuntimeException('secret@example.test'));

        $publisher->withdrawn(self::FEE, '1');
        $publisher->withdrawn(self::FEE, '2');

        foreach (['1', '2'] as $id) {
            $log->shouldHaveReceived('error')->withArgs(static fn (string $message, array $context): bool => $context === [
                'type' => self::FEE,
                'payment_id' => $id,
                'notice' => 'withdrawn',
                'reason' => 'dispatch',
                'exception' => RuntimeException::class,
            ])->once();
        }
    }

    private function rollingBack(Closure $change): void
    {
        try {
            DB::transaction(static function () use ($change): void {
                $change();

                throw new RuntimeException('It is undone.');
            });
        } catch (RuntimeException) {
            // What it published goes with it
        }
    }

    private function publisher(): PaymentPublisherInterface
    {
        Event::listen(PaymentAnnounced::class, function (PaymentAnnounced $event): void {
            $this->announced[] = $event->notice->value.' '.$event->sourceType.' '.$event->paymentId;
        });

        return $this->app->make(PaymentPublisherInterface::class);
    }
}
