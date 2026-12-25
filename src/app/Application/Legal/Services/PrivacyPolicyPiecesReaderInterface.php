<?php

declare(strict_types=1);

namespace App\Application\Legal\Services;

use App\Application\Legal\DTOs\PolicyPiecesSetDTO;

/**
 * What the modules say in the privacy policy, checked (core#1278). Scoped: read once per request or job.
 * It never throws and fails closed: a module whose class cannot be built or does not implement the
 * contract, that throws, or whose pieces are not valid (too long, markup, a key that is not its own or
 * is repeated, too many, none at all) is listed as unreadable and contributes nothing, so nobody composes a policy
 * that looks complete without it. Each is warned once a day (`privacy_pieces:warned:`) with module, class
 * and reason, an exception only by its class.
 */
interface PrivacyPolicyPiecesReaderInterface
{
    public function read(): PolicyPiecesSetDTO;
}
