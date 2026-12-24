<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Reserves;

use App\Application\Legal\Contracts\AbstractPrivacyPolicyPieces;
use App\Application\Legal\DTOs\PolicyLineDTO;
use App\Application\Legal\DTOs\PolicyListItemDTO;
use App\Domain\Legal\Enums\PolicyListSlot;

/**
 * Reserve for venue bookings (core#1285): the text the privacy policy had for the module, used while the module offers no pieces of its own.
 *
 * Delete this class and its line in PolicyReserves when the module publishes its pieces.
 */
final class VenueBookingsReserve extends AbstractPrivacyPolicyPieces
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
