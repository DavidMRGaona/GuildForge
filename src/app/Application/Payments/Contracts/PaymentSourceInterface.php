<?php

declare(strict_types=1);

namespace App\Application\Payments\Contracts;

use App\Application\Payments\DTOs\PaymentDescriptionDTO;
use App\Application\Payments\DTOs\PaymentDTO;
use App\Application\Payments\DTOs\PaymentHistoryPageDTO;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Offers the payments a module received to other modules (core#1024): membership fees, paid
 * registrations. The treasury enters each one in its book without knowing any module; nothing here
 * depends on it. It is not the fee schedule (core#1018), which says what something costs, not what
 * was paid.
 *
 * Modules return their implementations from ModuleServiceProvider::registerPaymentSources() and call
 * PaymentPublisherInterface whenever a payment is recorded, changed or withdrawn. Sources are built
 * from the container in each request or job that reads them; consumers read them through
 * PaymentReaderInterface, never directly.
 *
 * payment() and history() answer the same for everybody and never say who paid: they never read the
 * signed-in user, the session or the request. They run in queued jobs and commands, where nobody is
 * signed in; a query scoped to «what the current user may see» would answer nothing there.
 */
interface PaymentSourceInterface
{
    /**
     * `<module>.<thing>` (`memberships.fee`), starting with the module that registers it (`core.` for
     * the core). Consumers store it with every payment, so it never changes.
     */
    public function type(): string;

    /** Translated label for what is paid («Cuotas de socios») */
    public function label(): string;

    /**
     * The payment as it is now, or null when the source does not hold it: it does not exist, is not
     * paid, or is nothing the contract accepts as a payment (0 €, another currency). Null never means
     * annulled. Never throw for an unknown id; throw when it cannot be read, and never answer null for
     * a failure.
     */
    public function payment(string $paymentId): ?PaymentDTO;

    /**
     * Every payment made on `$since` or later, in a stable order, `$limit` at most per page: each one
     * as payment() would return it. `$cursor` is null for the first page and then the page's
     * nextCursor, opaque to the caller, who passes the same `$since` for the whole walk. Throw on a
     * cursor it cannot read (never start again from the first page).
     *
     * @param  string  $since  calendar day in the display zone, `YYYY-MM-DD`, included
     */
    public function history(string $since, ?string $cursor, int $limit): PaymentHistoryPageDTO;

    /**
     * How to show the payments asked for to `$viewer` (null: a guest), keyed by payment id, decided
     * with the module's own access rule: the payer's name and a link to the panel for who may see
     * them, a neutral title without a link («Cuota de socio») for anybody else. Leave out unknown ids.
     * Never an email or any other contact detail, whoever is viewing. The account name is only for who
     * may read it in the panel; anybody else gets the public one at most (see PaymentDescriptionDTO).
     *
     * @param  list<string>  $paymentIds
     * @return array<string, PaymentDescriptionDTO>
     */
    public function describe(array $paymentIds, ?Authenticatable $viewer): array;
}
