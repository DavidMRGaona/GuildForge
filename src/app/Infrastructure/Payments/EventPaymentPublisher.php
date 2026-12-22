<?php

declare(strict_types=1);

namespace App\Infrastructure\Payments;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Payments\Services\PaymentPublisherInterface;
use App\Domain\Activity\ActivityIdentifierRule;
use App\Domain\Payments\Events\PaymentAnnounced;
use App\Domain\Payments\PaymentNotice;
use App\Domain\Payments\ValueObjects\PaymentSourceType;
use App\Infrastructure\Impersonation\SafetyNet\ImpersonationSafetyNet;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Support\Facades\Log;
use Throwable;
use WeakMap;

/**
 * Dispatches PaymentAnnounced once the transaction of the default connection commits (core#1024), at
 * once outside one, and once per payment within one outermost transaction, savepoints included: the
 * strongest notice among those whose savepoint was not rolled back, so a withdrawal is never lost
 * behind another notice. Nothing while an impersonation lasts or inside its safety net: the change will
 * be rolled back, and nothing may leave the request.
 *
 * A listener's failure (a queue that cannot take the job) never reaches the module that published. That
 * and an invalid type or id are warned once a day for `recorded` and `changed`, which reading the history
 * brings back, and logged as an error every time for `withdrawn`, which nothing brings back.
 *
 * Known limit: Laravel runs the commit callbacks of a transaction one after another and stops at the
 * first that throws. One registered before this publisher's leaves its notices unannounced and unlogged,
 * as a process killed right after the commit does.
 */
final readonly class EventPaymentPublisher implements PaymentPublisherInterface
{
    private DailyWarnings $warnings;

    /**
     * The notices given in each open transaction, by payment. Keyed by Laravel's record of the
     * outermost one: when it rolls back the record is dropped, and its notices with it.
     *
     * @var WeakMap<DatabaseTransactionRecord, array<string, PendingPaymentNotices>>
     */
    private WeakMap $pending;

    public function __construct(
        private DatabaseManager $database,
        private ImpersonationContextInterface $impersonation,
        private ImpersonationSafetyNet $safetyNet,
        private Container $container,
    ) {
        $this->warnings = new DailyWarnings(
            PaymentSourceRegistry::WARNING_PREFIX,
            static fn (): Cache => $container->make(Cache::class),
        );
        $this->pending = new WeakMap;
    }

    public function recorded(string $sourceType, string $paymentId): void
    {
        $this->publish($sourceType, $paymentId, PaymentNotice::Recorded);
    }

    public function changed(string $sourceType, string $paymentId): void
    {
        $this->publish($sourceType, $paymentId, PaymentNotice::Changed);
    }

    public function withdrawn(string $sourceType, string $paymentId): void
    {
        $this->publish($sourceType, $paymentId, PaymentNotice::Withdrawn);
    }

    private function publish(string $sourceType, string $paymentId, PaymentNotice $notice): void
    {
        if ($this->impersonation->isActive() || $this->safetyNet->isEngaged()) {
            return;
        }

        $type = PaymentSourceType::tryFrom($sourceType);
        $id = ActivityIdentifierRule::stableId($paymentId);

        if (! $type instanceof PaymentSourceType || $id === null) {
            // Each one only when it is valid: otherwise it may be anything a module passed
            $context = [
                'type' => $type?->value,
                'payment_id' => $id,
                'notice' => $notice->value,
                'reason' => $type instanceof PaymentSourceType ? 'invalid_id' : 'invalid_type',
            ];

            if ($notice === PaymentNotice::Withdrawn) {
                Log::error('A payment withdrawal was given with an invalid type or id and announced to nobody; whoever keeps the payment has to review it by hand.', $context);

                return;
            }

            $this->warnings->warn('publisher|'.$sourceType, 'A payment was announced with an invalid type or id; it was dropped.', $context);

            return;
        }

        $pending = new PendingPaymentNotice(
            $notice,
            $this->noticesInCurrentTransaction($type->value.'|'.$id),
            fn (PaymentNotice $strongest) => $this->dispatch(new PaymentAnnounced($type->value, $id, $strongest)),
        );

        // Bound to the notice, so nothing else keeps it: it lives for as long as this callback may run
        $this->database->connection()->afterCommit($pending->committed(...));
    }

    private function dispatch(PaymentAnnounced $event): void
    {
        try {
            // Asked for now: a long-lived worker must not keep a dispatcher that was swapped meanwhile
            $this->container->make(Dispatcher::class)->dispatch($event);
        } catch (Throwable $exception) {
            $context = [
                'type' => $event->sourceType,
                'payment_id' => $event->paymentId,
                'notice' => $event->notice->value,
                'reason' => 'dispatch',
                'exception' => $exception::class,
            ];

            if ($event->notice === PaymentNotice::Withdrawn) {
                Log::error('A payment withdrawal could not be announced; whoever keeps the payment has to review it by hand.', $context);

                return;
            }

            // Once a day per type: a queue that is down would otherwise log on every save
            $this->warnings->warn('publisher-dispatch|'.$event->sourceType.'|'.$exception::class, 'A payment could not be announced; reading the history picks it up.', $context);
        }
    }

    /** Shared by everything published about a payment in the outermost open transaction (fresh ones outside any) */
    private function noticesInCurrentTransaction(string $key): PendingPaymentNotices
    {
        $transaction = $this->outermostTransaction();

        if (! $transaction instanceof DatabaseTransactionRecord) {
            return new PendingPaymentNotices;
        }

        $byPayment = $this->pending[$transaction] ?? [];
        $byPayment[$key] ??= new PendingPaymentNotices;
        $this->pending[$transaction] = $byPayment;

        return $byPayment[$key];
    }

    /**
     * The outermost open transaction of the default connection whose callbacks wait for a commit, or
     * null outside one (a test's own wrapping transaction does not count, as for afterCommit()).
     */
    private function outermostTransaction(): ?DatabaseTransactionRecord
    {
        $connection = $this->database->connection();

        if ($connection->transactionLevel() === 0 || ! $this->container->bound('db.transactions')) {
            return null;
        }

        $name = $connection->getName();

        return $this->container->make('db.transactions')->callbackApplicableTransactions()
            ->first(static fn (DatabaseTransactionRecord $record): bool => $record->connection === $name);
    }
}
