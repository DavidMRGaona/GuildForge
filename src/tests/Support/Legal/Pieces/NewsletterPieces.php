<?php

declare(strict_types=1);

namespace Tests\Support\Legal\Pieces;

use App\Application\Legal\Contracts\AbstractPrivacyPolicyPieces;
use App\Application\Legal\DTOs\PolicyListItemDTO;
use App\Domain\Legal\Enums\PolicyListSlot;

/** The phrases of a module whose provider is a processor (newsletter) */
final class NewsletterPieces extends AbstractPrivacyPolicyPieces
{
    public function listItems(): array
    {
        return [
            new PolicyListItemDTO(PolicyListSlot::Features, 'el boletín', 30),
            new PolicyListItemDTO(PolicyListSlot::Processors, 'envío del boletín'),
        ];
    }
}
