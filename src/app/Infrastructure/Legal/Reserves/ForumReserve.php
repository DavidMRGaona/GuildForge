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
 * Reserve for the forum (core#1285): the text the privacy policy had for the module, used while the module offers no pieces of its own.
 *
 * Delete this class and its line in PolicyReserves when the module publishes its pieces.
 */
final class ForumReserve extends AbstractPrivacyPolicyPieces
{
    public function uses(): array
    {
        return [
            new PolicyUseDTO(
                key: 'forum.posts',
                title: 'Foro',
                data: 'Lo que usted escribe y publica en el foro, sus personajes, sus "me gusta", lo que sigue y hasta dónde ha leído, y lo que se decide al moderar, para que pueda participar y hablar con otras personas del sitio.',
                legalBasis: 'Ejecución del servicio que usted solicita (art. 6.1.b RGPD).',
                legalBases: [PersonalDataLegalBasis::Contract],
                mandatory: 'No. Si no participa, no tratamos estos datos.',
                retention: 'Mientras la cuenta esté activa. Los mensajes que usted borra en el foro se vacían a los 30 días. Al anonimizarla, lo que publicó se conserva sin su nombre, para no dejar huecos en las conversaciones de otras personas.',
                order: 10,
            ),
            new PolicyUseDTO(
                key: 'forum.moderation',
                title: 'Moderación del foro',
                data: 'Las denuncias del foro, con su motivo y una nota, las suspensiones temporales y las decisiones de la moderación con su motivo, para mantener la convivencia y poder revisar esas decisiones.',
                legalBasis: 'Interés legítimo en la convivencia del sitio (art. 6.1.f RGPD).',
                legalBases: [PersonalDataLegalBasis::LegitimateInterests],
                mandatory: 'No. Solo si denuncia o si hay que moderar lo que hace.',
                retention: 'El registro de la moderación del foro, {{plazo_registros}}. Las denuncias cuentan desde que se resuelven y las suspensiones desde que terminan. No se borran una denuncia abierta, una suspensión en vigor ni la última entrada que explica por qué algo sigue oculto. Al anonimizar la cuenta se quitan los motivos de lo que se decidió sobre ella y queda qué se hizo y cuándo, sin su nombre.',
                order: 20,
            ),
        ];
    }

    public function retention(): array
    {
        return [
            new PolicyLineDTO('<strong>Registro de la moderación del foro:</strong> {{plazo_registros}}. Las denuncias, desde que se resuelven, y las suspensiones, desde que terminan.'),
        ];
    }

    public function recipients(): array
    {
        return [
            new PolicyLineDTO('Los servicios de contenido incrustado en el foro (YouTube, Vimeo, Twitch, Reddit, X, Bluesky, Instagram o TikTok), solo si usted carga ese contenido o ha aceptado sus cookies. Reciben su dirección IP.'),
        ];
    }

    public function transfers(): array
    {
        return [
            new PolicyLineDTO('Los servicios de contenido incrustado en el foro también pueden tratar datos fuera del Espacio Económico Europeo. No los contrata la asociación y se rigen por sus propias políticas de privacidad.'),
        ];
    }

    public function listItems(): array
    {
        return [
            new PolicyListItemDTO(PolicyListSlot::Written, 'publicaciones'),
            new PolicyListItemDTO(PolicyListSlot::MandatoryNotices, 'suspensiones del foro'),
            new PolicyListItemDTO(PolicyListSlot::Announced, 'se crea un tema del foro en una categoría que ella elija'),
        ];
    }
}
