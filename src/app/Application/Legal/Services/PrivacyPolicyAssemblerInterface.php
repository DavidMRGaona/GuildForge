<?php

declare(strict_types=1);

namespace App\Application\Legal\Services;

use App\Application\Legal\DTOs\PolicyAssemblyDTO;

/**
 * Puts the privacy policy together (core#1285): the text of the core, the pieces each module declares
 * (core#1278) or, until it declares them, the core's reserve for that module, joined in a fixed order
 * (modules by name, each module's own order). Scoped. It never throws and fails closed: a module that cannot
 * be read, did not load or has no text of any kind is listed in the answer with its reason, and the answer
 * is then not complete. The answer is in Spanish whatever the language of the site (PolicyAssemblyDTO::LANGUAGE).
 *
 * Nothing here saves or shows anything: the template and the notice of the panel keep working as they did
 * until the panel uses this (core#1286).
 */
interface PrivacyPolicyAssemblerInterface
{
    public function assemble(): PolicyAssemblyDTO;
}
