<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Reserves;

use App\Application\Legal\Contracts\AbstractPrivacyPolicyPieces;
use App\Application\Legal\DTOs\PolicyLineDTO;
use App\Application\Legal\DTOs\PolicyUseDTO;
use App\Domain\PersonalData\PersonalDataLegalBasis;

/**
 * Reserve for achievements (core#1285): the activities a person takes part in are read to work out their achievements.
 *
 * Delete this class and its line in PolicyReserves when the module publishes its pieces.
 */
final class AchievementsReserve extends AbstractPrivacyPolicyPieces
{
    public function uses(): array
    {
        return [
            new PolicyUseDTO(
                key: 'achievements.achievements',
                title: 'Logros',
                data: 'Las actividades en las que participa (con su papel y la fecha), los logros, los puntos y los retos que consigue, y los reconocimientos que da o recibe de otras personas, para calcular sus logros. Guardamos también el historial de lo que se concede o se retira, con el motivo que escribe el equipo. Las demás personas ven sus logros con el mes en que los consiguió y sus totales, nunca la actividad concreta. Puede ocultar sus logros y salir de la clasificación.',
                legalBasis: 'Interés legítimo de la asociación en reconocer la participación (art. 6.1.f RGPD). Para anunciar los logros poco frecuentes hace falta su consentimiento (art. 6.1.a), que viene desactivado.',
                legalBases: [PersonalDataLegalBasis::LegitimateInterests, PersonalDataLegalBasis::Consent],
                mandatory: 'No.',
                retention: 'Mientras exista la cuenta. Al anonimizarla se borran, y del historial queda solo qué se concedió o se retiró, sin su nombre ni el motivo.',
            ),
        ];
    }

    public function retention(): array
    {
        return [
            new PolicyLineDTO('<strong>Registro de logros:</strong> Mientras exista la cuenta.'),
        ];
    }
}
