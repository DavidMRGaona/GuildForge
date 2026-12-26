<?php

declare(strict_types=1);

namespace App\Application\Association\Grants\Services;

use App\Application\Association\Grants\DTOs\ReceivedGrantsResultDTO;

/**
 * The grants the association has been awarded (core#1026): what consumers (the transparency portal,
 * for instance) ask, never the module that keeps them.
 *
 * It never throws and fails closed: with two providers, one that cannot be built, throws or breaks
 * the contract, or a module that should be running and is not, the result is Unavailable, never an
 * empty list that would read as "no grants".
 */
interface ReceivedGrantsInterface
{
    public function current(): ReceivedGrantsResultDTO;
}
