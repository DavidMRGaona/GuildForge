<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Reserves;

use App\Application\Legal\Contracts\AbstractPrivacyPolicyPieces;
use App\Application\Legal\DTOs\PolicyLineDTO;
use App\Application\Legal\DTOs\PolicyUseDTO;
use App\Domain\PersonalData\PersonalDataLegalBasis;

/**
 * Reserve for the announcements on other platforms (core#1285): the text the privacy policy had for the module, used while the module offers no pieces of its own.
 *
 * Delete this class and its line in PolicyReserves when the module publishes its pieces.
 */
final class ChannelNotificationsReserve extends AbstractPrivacyPolicyPieces
{
    public function uses(): array
    {
        return [
            new PolicyUseDTO(
                key: 'channel-notifications.announcements',
                title: 'Anuncios en otras plataformas',
                data: 'Si la asociación lo ha activado, puede enviar un anuncio a Telegram, Discord, Slack o WhatsApp cuando {{anunciado}}. El anuncio lleva el título, un extracto, el enlace y, a veces, la imagen. El extracto de lo que escribe una persona no lleva el nombre de quien lo escribe. Solo los artículos llevan el nombre público del autor. Si avisa por WhatsApp, guarda también los teléfonos de quienes quieren recibir esos avisos, y WhatsApp recibe además ese teléfono.',
                legalBasis: 'Interés legítimo en difundir lo que publica la asociación (art. 6.1.f RGPD) para el nombre del autor y los extractos, y consentimiento (art. 6.1.a) para quien da su teléfono. Para las imágenes, lo indicado en "Fotografías".',
                legalBases: [PersonalDataLegalBasis::LegitimateInterests, PersonalDataLegalBasis::Consent],
                mandatory: 'No.',
                retention: 'Lo enviado a una plataforma no se puede retirar desde la web, hay que borrarlo en esa plataforma. Los teléfonos de WhatsApp se guardan hasta que la persona pide que se quiten.',
                order: 10,
            ),
        ];
    }

    public function recipients(): array
    {
        return [
            new PolicyLineDTO('Las plataformas de anuncios (Telegram, Discord, Slack o WhatsApp), si la asociación las usa, que reciben lo que se anuncia y, en los artículos, el nombre público del autor.'),
        ];
    }

    public function transfers(): array
    {
        return [
            new PolicyLineDTO('Las plataformas de anuncios, si la asociación las usa, también pueden tratar lo que se anuncia, incluido el nombre público del autor de un artículo, fuera del Espacio Económico Europeo. No las contrata la asociación y se rigen por sus propias políticas de privacidad.'),
        ];
    }
}
