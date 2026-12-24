<?php

declare(strict_types=1);

namespace Tests\Support\Legal\Pieces;

use App\Application\Legal\Contracts\AbstractPrivacyPolicyPieces;
use App\Application\Legal\DTOs\PolicyListItemDTO;
use App\Application\Legal\DTOs\PolicyUseDTO;
use App\Domain\Legal\Enums\PolicyListSlot;
use App\Domain\PersonalData\PersonalDataLegalBasis;

/**
 * A module that only fills gaps of the shared block of registrations (core#1278).
 */
final class EventRegistrationsPieces extends AbstractPrivacyPolicyPieces
{
    public function uses(): array
    {
        return [
            new PolicyUseDTO(
                key: 'event-registrations.notification_addresses',
                title: 'Correo de avisos de quien organiza',
                data: 'El correo que quien organiza un evento indica para recibir los avisos de las inscripciones.',
                legalBasis: 'Interés legítimo en que quien organiza reciba los avisos de su evento (art. 6.1.f RGPD).',
                legalBases: [PersonalDataLegalBasis::LegitimateInterests],
                mandatory: 'No. Si no lo indica, no recibe esos avisos.',
                retention: 'La indicada en el apartado {{apartado_plazos}}.',
                order: 10,
            ),
        ];
    }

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
