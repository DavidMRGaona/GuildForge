<?php

declare(strict_types=1);

namespace Tests\Support\Legal;

use App\Application\Legal\Contracts\AbstractPrivacyPolicyPieces;
use App\Application\Legal\DTOs\PolicyListItemDTO;
use App\Application\Legal\DTOs\PolicyUseDTO;
use App\Domain\Legal\Enums\PolicyListSlot;
use App\Domain\PersonalData\PersonalDataLegalBasis;

/**
 * What a module that has published its own pieces says, so it wins over the core's reserve (core#1285).
 */
final class OwnForumPieces extends AbstractPrivacyPolicyPieces
{
    public function uses(): array
    {
        return [
            new PolicyUseDTO(
                key: 'forum.conversations',
                title: 'Conversaciones del foro',
                data: 'Lo que escribe en las conversaciones del foro, para que otras personas puedan responderle.',
                legalBasis: 'Ejecución del servicio que usted solicita (art. 6.1.b RGPD).',
                legalBases: [PersonalDataLegalBasis::Contract],
                mandatory: 'No.',
                retention: 'La indicada en el apartado {{apartado_plazos}}.',
            ),
        ];
    }

    public function listItems(): array
    {
        return [new PolicyListItemDTO(PolicyListSlot::Written, 'conversaciones')];
    }
}
