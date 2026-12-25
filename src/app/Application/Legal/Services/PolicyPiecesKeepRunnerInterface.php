<?php

declare(strict_types=1);

namespace App\Application\Legal\Services;

/**
 * Keeps what a module says in the privacy policy from a fresh PHP process (core#1288). The one that just
 * replaced its files still has the previous version's classes loaded, and would keep the old text as the new
 * version's. And whatever the module's code does there, even an error PHP cannot recover from, never reaches
 * the update, the uninstall or the review of the other modules.
 */
interface PolicyPiecesKeepRunnerInterface
{
    /**
     * Never throws. False, and logged, when the process did not end well: the copy stays as it was and the
     * daily review tries again. A module whose text is refused is an answer, not a failure.
     */
    public function keep(string $module): bool;
}
