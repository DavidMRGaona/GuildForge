<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Reserves;

use App\Application\Legal\Contracts\AbstractPrivacyPolicyPieces;
use App\Application\Legal\DTOs\PolicyLineDTO;
use App\Application\Legal\DTOs\PolicyListItemDTO;
use App\Application\Legal\DTOs\PolicyUseDTO;
use App\Domain\Legal\Enums\PolicyListSlot;
use App\Domain\PersonalData\PersonalDataLegalBasis;

/**
 * Reserve for tournaments (core#1285): the text the privacy policy had for the module, used while the module offers no pieces of its own.
 *
 * Delete this class and its line in PolicyReserves when the module publishes its pieces.
 */
final class TournamentsReserve extends AbstractPrivacyPolicyPieces
{
    public function uses(): array
    {
        return [
            new PolicyUseDTO(
                key: 'tournaments.results',
                title: 'Resultados de torneos',
                data: 'Los resultados que comunica o disputa en un torneo, para llevar las rondas y la clasificación.',
                legalBasis: 'Ejecución del servicio que usted solicita (art. 6.1.b RGPD).',
                legalBases: [PersonalDataLegalBasis::Contract],
                mandatory: 'Sí, si juega en el torneo.',
                retention: 'La indicada en el apartado {{apartado_plazos}}.',
                order: 10,
            ),
            new PolicyUseDTO(
                key: 'tournaments.notification_address',
                title: 'Correo de avisos de quien organiza un torneo',
                data: 'El correo que quien organiza un torneo indica para recibir sus avisos.',
                legalBasis: 'Interés legítimo en que quien organiza reciba los avisos de su torneo (art. 6.1.f RGPD).',
                legalBases: [PersonalDataLegalBasis::LegitimateInterests],
                mandatory: 'No. Si no lo indica, no recibe esos avisos.',
                retention: 'Mientras el torneo lo tenga indicado o hasta que pida que se quite.',
                order: 20,
            ),
        ];
    }

    public function recipients(): array
    {
        return [
            new PolicyLineDTO('Cualquier persona, que puede ver su nombre público si participa en un torneo, en la lista de inscritos (si el torneo la muestra), en las rondas con sus resultados y en la clasificación. Si se inscribió sin cuenta, sale el nombre que dio.'),
        ];
    }

    public function listItems(): array
    {
        return [
            new PolicyListItemDTO(PolicyListSlot::Places, 'torneos'),
            new PolicyListItemDTO(PolicyListSlot::Participation, 'torneos'),
            new PolicyListItemDTO(PolicyListSlot::GuestOrigins, 'se inscriben en una actividad'),
            new PolicyListItemDTO(PolicyListSlot::Notes, 'sus inscripciones'),
            new PolicyListItemDTO(PolicyListSlot::OwnRecords, 'inscripciones'),
            new PolicyListItemDTO(PolicyListSlot::MandatoryNotices, 'inscripciones'),
            new PolicyListItemDTO(PolicyListSlot::DuplicateGuardEnds, 'empieza el torneo'),
            new PolicyListItemDTO(PolicyListSlot::ManagedThings, 'los torneos'),
        ];
    }
}
