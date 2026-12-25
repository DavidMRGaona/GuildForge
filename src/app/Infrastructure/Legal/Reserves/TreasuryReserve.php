<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Reserves;

use App\Application\Legal\Contracts\AbstractPrivacyPolicyPieces;
use App\Application\Legal\DTOs\PolicyLineDTO;
use App\Application\Legal\DTOs\PolicyUseDTO;
use App\Domain\PersonalData\PersonalDataLegalBasis;

/**
 * Reserve for the treasury (core#1285): the books of the association name who pays and who collects.
 *
 * Delete this class and its line in PolicyReserves when the module publishes its pieces.
 */
final class TreasuryReserve extends AbstractPrivacyPolicyPieces
{
    public function uses(): array
    {
        return [
            new PolicyUseDTO(
                key: 'treasury.accounting',
                title: 'Contabilidad',
                data: 'Las anotaciones de la contabilidad de la asociación, que pueden incluir el nombre de quien paga o cobra, la identificación fiscal de quien emite una factura, el nombre de quien las hizo y el texto de los movimientos del banco.',
                legalBasis: 'Cumplimiento de obligaciones legales (art. 6.1.c RGPD): la contabilidad se lleva por obligación legal.',
                legalBases: [PersonalDataLegalBasis::LegalObligation],
                mandatory: 'No siempre. Se anota cuando hace falta para justificar el movimiento.',
                retention: 'Lo que obliga la ley, aunque se anonimice la cuenta: las anotaciones siguen llevando el nombre de quien paga o cobra.',
            ),
        ];
    }

    public function retention(): array
    {
        return [
            new PolicyLineDTO(PolicyReserves::FISCAL_RETENTION),
        ];
    }
}
