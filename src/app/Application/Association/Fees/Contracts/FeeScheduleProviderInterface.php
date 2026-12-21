<?php

declare(strict_types=1);

namespace App\Application\Association\Fees\Contracts;

use App\Application\Association\Fees\DTOs\CurrentFeeDTO;

/**
 * What the module that keeps the association's fees implements (core#1018), returned from
 * `ModuleServiceProvider::registerFeeScheduleProvider()`. One module offers it at most: with two,
 * neither counts. Consumers never call it: they read FeeScheduleInterface.
 *
 * It answers the same for everybody (never reads the signed-in user, the session or the request)
 * and reports only fees, never a member or a payment.
 */
interface FeeScheduleProviderInterface
{
    /**
     * The fees in force now, in the order they should be shown; an empty list when there are none.
     *
     * @return list<CurrentFeeDTO>
     */
    public function currentFees(): array;
}
