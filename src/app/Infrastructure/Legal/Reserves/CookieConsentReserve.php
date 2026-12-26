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
 * Reserve for cookie consent (core#1285): the text the privacy policy had for the module, used while the module offers no pieces of its own.
 *
 * Delete this class and its line in PolicyReserves when the module publishes its pieces.
 */
final class CookieConsentReserve extends AbstractPrivacyPolicyPieces
{
    public function uses(): array
    {
        return [
            new PolicyUseDTO(
                key: 'cookie-consent.choice',
                title: 'Elección sobre las cookies',
                data: 'Su elección sobre las cookies, que guardamos junto con un identificador de visitante, su cuenta si tiene la sesión iniciada, los datos de su navegador y una huella de su dirección IP que por sí sola no permite recuperarla, para poder demostrar que la dio.',
                legalBasis: 'Cumplimiento de obligaciones legales, como poder demostrar su consentimiento (art. 6.1.c y art. 7.1 RGPD).',
                legalBases: [PersonalDataLegalBasis::LegalObligation],
                mandatory: 'No. Puede rechazar las cookies que no sean necesarias.',
                retention: 'Mientras su elección valga y, después, durante {{plazo_cookies}}. Véase nuestra política de cookies.',
                order: 10,
            ),
        ];
    }

    public function retention(): array
    {
        return [
            new PolicyLineDTO('<strong>Registro de su elección sobre las cookies:</strong> Mientras su elección valga y, después, durante {{plazo_cookies}}.'),
        ];
    }

    public function listItems(): array
    {
        return [
            new PolicyListItemDTO(PolicyListSlot::NavigationData, 'su elección sobre las cookies'),
        ];
    }
}
