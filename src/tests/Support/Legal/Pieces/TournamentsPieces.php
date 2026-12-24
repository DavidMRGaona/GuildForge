<?php

declare(strict_types=1);

namespace Tests\Support\Legal\Pieces;

use App\Application\Legal\Contracts\AbstractPrivacyPolicyPieces;
use App\Application\Legal\DTOs\PolicyLineDTO;
use App\Application\Legal\DTOs\PolicyListItemDTO;
use App\Application\Legal\DTOs\PolicyUseDTO;
use App\Domain\Legal\Enums\PolicyListSlot;
use App\Domain\PersonalData\PersonalDataLegalBasis;

/**
 * A module written against the contract (core#1278): the results are its own, the rest are phrases in the gaps of the shared blocks.
 */
final class TournamentsPieces extends AbstractPrivacyPolicyPieces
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
        ];
    }

    public function recipients(): array
    {
        return [
            new PolicyLineDTO('Cualquier persona, que puede ver su nombre si participa en un torneo, en la lista de inscritos (si el torneo la muestra), en las rondas con sus resultados y en la clasificación.'),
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
