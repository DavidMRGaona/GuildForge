<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Reserves;

use App\Application\Legal\Contracts\AbstractPrivacyPolicyPieces;
use App\Application\Legal\DTOs\PolicyListItemDTO;
use App\Application\Legal\DTOs\PolicyUseDTO;
use App\Domain\Legal\Enums\PolicyListSlot;
use App\Domain\PersonalData\PersonalDataLegalBasis;

/**
 * Reserve for the newsletter (core#1285): the text the privacy policy had for the module, used while the module offers no pieces of its own.
 *
 * Delete this class and its line in PolicyReserves when the module publishes its pieces.
 */
final class NewsletterReserve extends AbstractPrivacyPolicyPieces
{
    public function uses(): array
    {
        return [
            new PolicyUseDTO(
                key: 'newsletter.subscription',
                title: 'Boletín',
                data: 'Su correo electrónico y, si nos lo da, su nombre, para enviarle el boletín con las novedades de la asociación. Si se suscribe desde su cuenta o al registrarse, el nombre es su nombre público. Si no tiene, solo se envía su correo. El proveedor del envío anota además su dirección IP, su ubicación aproximada, su idioma y qué correos abre y en qué enlaces pulsa, para demostrar su consentimiento y saber si los correos llegan y se leen. Si marca la casilla del boletín al registrarse, solo se le apunta cuando verifica su correo. Hasta entonces solo guardamos que la marcó, durante 30 días como máximo.',
                legalBasis: 'Su consentimiento (art. 6.1.a RGPD), que puede retirar cuando quiera.',
                legalBases: [PersonalDataLegalBasis::Consent],
                mandatory: 'No. Si no nos da su correo, no recibirá el boletín.',
                retention: 'Hasta que se dé de baja del boletín o retire su consentimiento. Al darse de baja, el proveedor guarda su dirección marcada como baja para no volver a escribirle, y la borra del todo cuando se suprimen sus datos. Si da de baja su cuenta, puede seguir recibiéndolo durante el plazo de gracia ({{plazo_baja}}), hasta que la cuenta se anonimiza. Mientras el proveedor termina de borrar sus datos, guardamos un identificador de su correo cifrado. Después, durante 30 días, guardamos una huella que por sí sola no permite recuperar el correo, para no volver a apuntarle por error.',
                order: 10,
            ),
        ];
    }

    public function listItems(): array
    {
        return [
            new PolicyListItemDTO(PolicyListSlot::Processors, 'envío del boletín (si está suscrito)'),
            new PolicyListItemDTO(PolicyListSlot::OutsideEeaProviders, 'envío del boletín'),
        ];
    }
}
