<?php

declare(strict_types=1);

namespace App\Application\Association\Fees\Services;

use App\Application\Association\Fees\DTOs\FeeScheduleResultDTO;

/**
 * The fees in force (core#1018): what consumers (the transparency portal, for instance) ask,
 * never the module that offers them.
 *
 * It never throws and fails closed: without a provider, with two, or when the provider cannot be
 * built, throws or breaks the contract, the result is Unavailable with no fees, never an empty
 * list that would read as "no fees".
 */
interface FeeScheduleInterface
{
    public function currentFees(): FeeScheduleResultDTO;
}
