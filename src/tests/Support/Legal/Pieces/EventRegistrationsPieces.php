<?php

declare(strict_types=1);

namespace Tests\Support\Legal\Pieces;

use App\Application\Legal\Contracts\AbstractPrivacyPolicyPieces;
use App\Application\Legal\DTOs\PolicyListItemDTO;
use App\Domain\Legal\Enums\PolicyListSlot;

/**
 * A module that only fills gaps of the shared block of registrations (core#1278).
 */
final class EventRegistrationsPieces extends AbstractPrivacyPolicyPieces
{
    public function listItems(): array
    {
        return [
            new PolicyListItemDTO(PolicyListSlot::Places, 'eventos'),
            new PolicyListItemDTO(PolicyListSlot::Participation, 'inscripciones'),
            new PolicyListItemDTO(PolicyListSlot::GuestOrigins, 'se inscriben en una actividad'),
            new PolicyListItemDTO(PolicyListSlot::Notes, 'sus inscripciones'),
            new PolicyListItemDTO(PolicyListSlot::OwnRecords, 'inscripciones'),
            new PolicyListItemDTO(PolicyListSlot::MandatoryNotices, 'inscripciones'),
        ];
    }
}
