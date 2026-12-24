<?php

declare(strict_types=1);

namespace Tests\Support\Legal\Pieces;

use App\Application\Legal\Contracts\AbstractPrivacyPolicyPieces;
use App\Application\Legal\DTOs\PolicyLineDTO;
use App\Application\Legal\DTOs\PolicyListItemDTO;
use App\Domain\Legal\Enums\PolicyListSlot;

/**
 * A module that only fills gaps of the shared block of registrations and bookings (core#1278), and says what
 * happens to its future bookings when somebody leaves.
 */
final class VenueBookingsPieces extends AbstractPrivacyPolicyPieces
{
    public function leaving(): array
    {
        return [new PolicyLineDTO('Al anonimizar la cuenta se cancelan sus reservas futuras que no estén ligadas a una actividad.')];
    }

    public function listItems(): array
    {
        return [
            new PolicyListItemDTO(PolicyListSlot::Bookings, 'sus reservas'),
            new PolicyListItemDTO(PolicyListSlot::Participation, 'reservas'),
            new PolicyListItemDTO(PolicyListSlot::Notes, 'sus reservas'),
            new PolicyListItemDTO(PolicyListSlot::OwnRecords, 'reservas'),
            new PolicyListItemDTO(PolicyListSlot::MandatoryNotices, 'reservas'),
        ];
    }
}
