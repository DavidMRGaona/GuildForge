<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Reserves;

use App\Application\Legal\Contracts\AbstractPrivacyPolicyPieces;
use App\Application\Legal\DTOs\PolicyLineDTO;
use App\Application\Legal\DTOs\PolicyUseDTO;
use App\Domain\PersonalData\PersonalDataLegalBasis;

/**
 * Reserve for announcements (core#1285): which pop-up windows a person has seen or closed.
 *
 * Delete this class and its line in PolicyReserves when the module publishes its pieces.
 */
final class AnnouncementsReserve extends AbstractPrivacyPolicyPieces
{
    public function uses(): array
    {
        return [
            new PolicyUseDTO(
                key: 'announcements.popups',
                title: 'Ventanas emergentes',
                data: 'Cuáles de las ventanas emergentes ha visto o cerrado, para no volver a mostrárselas en otro dispositivo.',
                legalBasis: 'Interés legítimo en no molestarle con lo ya visto (art. 6.1.f RGPD).',
                legalBases: [PersonalDataLegalBasis::LegitimateInterests],
                mandatory: 'No.',
                retention: 'Mientras exista la cuenta.',
            ),
        ];
    }

    public function retention(): array
    {
        return [
            new PolicyLineDTO('<strong>Registro de ventanas emergentes vistas:</strong> Mientras exista la cuenta.'),
        ];
    }
}
