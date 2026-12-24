<?php

declare(strict_types=1);

namespace Tests\Support\Legal\Pieces;

use App\Application\Legal\Contracts\AbstractPrivacyPolicyPieces;
use App\Application\Legal\DTOs\PolicyListItemDTO;
use App\Domain\Legal\Enums\PolicyListSlot;

/** The phrases of a module that only lists itself in the sentences of the core (surveys) */
final class SurveysPieces extends AbstractPrivacyPolicyPieces
{
    public function listItems(): array
    {
        return [
            new PolicyListItemDTO(PolicyListSlot::Features, 'las encuestas', 40),
            new PolicyListItemDTO(PolicyListSlot::Written, 'respuestas a encuestas'),
            new PolicyListItemDTO(PolicyListSlot::GuestOrigins, 'responden a una encuesta'),
            new PolicyListItemDTO(PolicyListSlot::OwnRecords, 'respuestas a encuestas'),
            new PolicyListItemDTO(PolicyListSlot::ManagedThings, 'las encuestas'),
            new PolicyListItemDTO(PolicyListSlot::Announced, 'abre una encuesta general'),
        ];
    }
}
