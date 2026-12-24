<?php

declare(strict_types=1);

namespace Tests\Support\Legal;

use App\Application\Legal\Contracts\AbstractPrivacyPolicyPieces;
use App\Application\Legal\DTOs\PolicyCategoryDTO;
use App\Application\Legal\DTOs\PolicyLineDTO;
use App\Application\Legal\DTOs\PolicyUseDTO;
use App\Domain\PersonalData\PersonalDataLegalBasis;

/**
 * A module the core does not know, with something in every section, to see where its text goes (core#1285).
 */
final class OwnAlphaPieces extends AbstractPrivacyPolicyPieces
{
    public function uses(): array
    {
        return [
            new PolicyUseDTO(
                key: 'alpha-club.members',
                title: 'Club alfa',
                data: 'Lo que Club alfa guarda de usted.',
                legalBasis: 'Ejecución del servicio que usted solicita (art. 6.1.b RGPD).',
                legalBases: [PersonalDataLegalBasis::Contract],
                mandatory: 'No.',
                retention: 'La indicada en el apartado {{apartado_plazos}}.',
            ),
        ];
    }

    public function categories(): array
    {
        return [new PolicyCategoryDTO('Datos de Club alfa', 'Lo que guarda Club alfa.')];
    }

    public function retention(): array
    {
        return [new PolicyLineDTO('<strong>Registro de Club alfa:</strong> Mientras exista la cuenta.')];
    }

    public function recipients(): array
    {
        return [new PolicyLineDTO('Quien lleva Club alfa, que ve lo que guarda.')];
    }
}
