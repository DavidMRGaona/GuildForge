<?php

declare(strict_types=1);

namespace App\Application\Legal\Services;

use App\Application\Legal\DTOs\PolicyPiecesReviewDTO;
use Throwable;

/**
 * Asks an installed module what it says in the privacy policy and keeps it (core#1288), so the policy goes on
 * saying it when its code is not there: turned off, broken by an update or uninstalled. A disabled module whose
 * files are there is asked too, without turning it on.
 *
 * A module that cannot be read, or whose pieces are not valid, never touches the copy it has. Only one that says
 * it keeps nothing about people loses it.
 *
 * It runs the module's code, so it is for a process of its own (PolicyPiecesKeepRunnerInterface): an error PHP
 * cannot recover from (a class that does not fit the contract) ends the process, and a class already loaded
 * goes on saying what the previous version said.
 */
interface PolicyPiecesKeeperInterface
{
    /**
     * The modules that may have something to keep: those turned on once, sorted.
     *
     * @return list<string>
     *
     * @throws Throwable when they cannot be read: never an empty list for a failure
     */
    public function modules(): array;

    /**
     * Never throws.
     */
    public function review(string $module): PolicyPiecesReviewDTO;
}
