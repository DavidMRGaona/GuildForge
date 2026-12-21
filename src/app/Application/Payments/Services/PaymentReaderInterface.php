<?php

declare(strict_types=1);

namespace App\Application\Payments\Services;

use App\Application\Payments\DTOs\PaymentDescriptionsResultDTO;
use App\Application\Payments\DTOs\PaymentHistoryResultDTO;
use App\Application\Payments\DTOs\PaymentResultDTO;
use App\Application\Payments\DTOs\PaymentSourceSummaryDTO;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * How a consumer reads payment sources (core#1024), instead of calling them: it builds the source for
 * the call, catches anything it throws, checks what it returns and warns once a day per type and
 * reason. It never throws. Every result says whether it was read: «the source does not hold this
 * payment» is told apart from «the source is missing or failed», and neither means annulled: only a
 * `withdrawn` notice does. `Missing` is only for a type no module registers; a registered one that
 * cannot be offered now is `Failed`. Payment ids that are UUIDs are compared in lower case.
 */
interface PaymentReaderInterface
{
    /**
     * The sources offered now, with their labels; one that fails to build or to give its label is left out.
     *
     * @return list<PaymentSourceSummaryDTO>
     */
    public function sources(): array;

    /**
     * The payment as it is now. One that breaks the contract is `Failed`, never «no payment». An id
     * that cannot be a payment's is read without one, without asking the source.
     */
    public function payment(string $type, string $paymentId): PaymentResultDTO;

    /**
     * One page of the payments made on `$since` or later. `$limit` is kept within 1 and
     * PaymentHistoryPageDTO::MAX_LIMIT. A payment that breaks the contract, is older than `$since` or
     * comes twice in the page is left out alone and told in the result; a page longer than asked or
     * whose next cursor is the one asked for is `Failed`, and so is a `$since` that is not a day. Only a
     * page pointing back to itself is caught: a walk keeps the cursors it has seen (or a cap on pages)
     * and stops when one comes back.
     *
     * @param  string  $since  calendar day in the display zone, `YYYY-MM-DD`, included
     */
    public function history(string $type, string $since, ?string $cursor, int $limit): PaymentHistoryResultDTO;

    /**
     * Only payments asked for, each once; anything else the source returns is dropped, and so are a
     * description holding an email and a link that is neither a path of the site nor an https address
     * (the title stays). An answer with nothing well formed in it is failed.
     *
     * @param  list<string>  $paymentIds
     */
    public function describe(string $type, array $paymentIds, ?Authenticatable $viewer): PaymentDescriptionsResultDTO;
}
