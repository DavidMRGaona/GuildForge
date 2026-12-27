<?php

declare(strict_types=1);

namespace App\Application\Legal\Services;

use App\Application\Legal\DTOs\PolicyAssemblyDTO;

/**
 * Puts the privacy policy together in a PHP process of its own (core#1286). It asks every module, and one whose code
 * ends its process (a signature that does not fit the contract) would take the panel down with it. Whoever shows or
 * applies an assembled policy goes through SharedPolicyAssemblyInterface, which is what calls this one, never through
 * PrivacyPolicyAssemblerInterface.
 */
interface PolicyAssemblyRunnerInterface
{
    /**
     * Never throws. Null, and logged, when the process did not end well or its answer cannot be read.
     */
    public function assemble(): ?PolicyAssemblyDTO;
}
