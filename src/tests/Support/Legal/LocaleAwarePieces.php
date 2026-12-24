<?php

declare(strict_types=1);

namespace Tests\Support\Legal;

use App\Application\Legal\Contracts\AbstractPrivacyPolicyPieces;
use App\Application\Legal\DTOs\PolicyLineDTO;

/**
 * Says in which language it was built, to see in which language the reader builds it (core#1285).
 */
final class LocaleAwarePieces extends AbstractPrivacyPolicyPieces
{
    public function recipients(): array
    {
        return [new PolicyLineDTO('Lo que se lee en '.app()->getLocale().'.')];
    }
}
