<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Reserves;

use App\Application\Legal\Contracts\AbstractPrivacyPolicyPieces;
use App\Application\Legal\DTOs\PolicyLineDTO;
use App\Application\Legal\DTOs\PolicyUseDTO;
use App\Domain\PersonalData\PersonalDataLegalBasis;

/**
 * Reserve for the transparency portal (core#1285): requests and proposals to the board, and who forms it.
 *
 * Delete this class and its line in PolicyReserves when the module publishes its pieces.
 */
final class TransparencyReserve extends AbstractPrivacyPolicyPieces
{
    public function uses(): array
    {
        return [
            new PolicyUseDTO(
                key: 'transparency.portal',
                title: 'Portal de transparencia',
                data: 'Las solicitudes de documentación o información a la junta y su respuesta, las propuestas para el orden del día y su respuesta, y el nombre, el cargo y las fechas de quienes forman la junta. Los cargos los ven los socios o cualquiera, según decida la asociación. Las solicitudes y las propuestas nunca son públicas. Guardamos quién respondió cada solicitud o propuesta, y solo lo ve quien gestiona el portal. Los documentos del portal, como las actas, pueden nombrar a personas.',
                legalBasis: 'Obligación legal de atender el derecho de los socios a la información (art. 6.1.c RGPD) para las solicitudes, ejecución de la relación asociativa (art. 6.1.b) para las propuestas e interés legítimo en informar de quién forma la junta y en saber quién respondió cada cosa (art. 6.1.f) para los cargos y las respuestas.',
                legalBases: [PersonalDataLegalBasis::LegalObligation, PersonalDataLegalBasis::Contract, PersonalDataLegalBasis::LegitimateInterests],
                mandatory: 'No. Solo si quiere pedir o proponer algo.',
                retention: 'Las solicitudes y las propuestas, mientras exista la cuenta. El nombre de un cargo ligado a una cuenta anonimizada se borra cuando pasa el plazo de los socios desde que lo dejó, salvo que la asociación haya desactivado ese plazo. Si el cargo no estaba ligado a una cuenta, hay que pedir que se borre.',
            ),
        ];
    }

    public function retention(): array
    {
        return [
            new PolicyLineDTO('<strong>Registro de solicitudes y propuestas al portal de transparencia:</strong> Mientras exista la cuenta.'),
        ];
    }
}
