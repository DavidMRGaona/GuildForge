<?php

declare(strict_types=1);

namespace App\Application\Legal\Services;

use App\Application\Legal\DTOs\PolicyAssemblyDTO;

/**
 * Puts the privacy policy together (core#1285): the text of the core, the pieces each module declares
 * (core#1278), the copy kept of what it said when it cannot say it now (core#1288) or, without one, the
 * core's reserve for that module, joined in a fixed order (modules by name, each module's own order). Scoped.
 * It never throws and fails closed: a module that cannot be read, did not load, whose copy cannot be read or
 * that has no text of any kind is listed in the answer with its reason, and the answer is then not complete. The answer is in Spanish whatever the language of the site (PolicyAssemblyDTO::LANGUAGE).
 *
 * It runs the code of every module, so nothing in a web request asks it directly: PolicyAssemblyRunnerInterface runs
 * it in a process of its own (core#1286). Nothing here saves or shows anything.
 */
interface PrivacyPolicyAssemblerInterface
{
    public function assemble(): PolicyAssemblyDTO;
}
