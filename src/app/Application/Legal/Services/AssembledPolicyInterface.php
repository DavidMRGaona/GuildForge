<?php

declare(strict_types=1);

namespace App\Application\Legal\Services;

use App\Application\Legal\DTOs\PolicyApplicationDTO;
use App\Domain\Legal\Exceptions\LegalHistoryNotWritableException;
use App\Domain\Legal\Exceptions\LegalTextChangedMeanwhileException;
use App\Domain\Legal\Exceptions\LegalTextNotReadableException;

/**
 * Applies the policy put together from the modules (core#1286): from then on it is what the page shows, until
 * somebody applies another or goes back to a text of their own. The own text is kept as it was.
 */
interface AssembledPolicyInterface
{
    /**
     * Puts the policy together again (once, or the one put together a few seconds ago, SharedPolicyAssemblyInterface)
     * and applies it only when it is what the person was looking at. The text, the mode and the version of the history
     * are written in one transaction: all of it or nothing. When it is not applied, the answer says why and what came
     * out this time, so nobody has to put it together again to show it.
     *
     * @param  string  $seen  PolicyAssemblyDTO::fingerprint() of what the person was shown
     * @param  string  $state  PrivacyPolicyStateDTO::fingerprint() of what was stored when the page opened
     * @param  bool  $gapsAccepted  the person said they know what is missing, needed when it is not complete
     *
     * @throws LegalTextChangedMeanwhileException
     * @throws LegalTextNotReadableException
     * @throws LegalHistoryNotWritableException also while impersonating, in any mode
     */
    public function apply(string $seen, string $state, bool $gapsAccepted, ?string $actorId): PolicyApplicationDTO;
}
