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
 * A hard module written against the contract (core#1278): what it publishes, its moderation with a
 * period of its own label, embedded services that receive an address, and what is announced elsewhere.
 */
final class ForumPieces extends AbstractPrivacyPolicyPieces
{
    public function uses(): array
    {
        return [
            new PolicyUseDTO(
                key: 'forum.posts',
                title: 'Foro',
                data: 'lo que usted escribe y publica en el foro, sus personajes, sus "me gusta", lo que sigue y hasta dónde ha leído, para que pueda participar y hablar con otras personas del sitio.',
                legalBasis: 'ejecución del servicio que usted solicita (art. 6.1.b RGPD).',
                legalBases: [PersonalDataLegalBasis::Contract],
                mandatory: 'no. Si no participa, no tratamos estos datos.',
                retention: 'mientras la cuenta esté activa. Los mensajes que usted borra en el foro se vacían a los 30 días. Al anonimizarla, lo que publicó se conserva sin su nombre, para no dejar huecos en las conversaciones de otras personas.',
                order: 10,
            ),
            new PolicyUseDTO(
                key: 'forum.moderation',
                title: 'Moderación del foro',
                data: 'las denuncias del foro, con su motivo y una nota, las suspensiones temporales y las decisiones de la moderación con su motivo, para mantener la convivencia y poder revisar esas decisiones.',
                legalBasis: 'interés legítimo en la convivencia del sitio (art. 6.1.f RGPD).',
                legalBases: [PersonalDataLegalBasis::LegitimateInterests],
                mandatory: 'no. Solo si denuncia o si hay que moderar lo que hace.',
                retention: 'el registro de la moderación del foro, {{plazo_registros}}. Las denuncias cuentan desde que se resuelven y las suspensiones desde que terminan. No se borran una denuncia abierta, una suspensión en vigor ni la última entrada que explica por qué algo sigue oculto.',
                order: 20,
            ),
        ];
    }

    public function retention(): array
    {
        return [
            new PolicyLineDTO('Registro de la moderación del foro: {{plazo_registros}}. Las denuncias, desde que se resuelven, y las suspensiones, desde que terminan.'),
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
            new PolicyListItemDTO(PolicyListSlot::Features, 'el foro', 70),
            new PolicyListItemDTO(PolicyListSlot::Mandatory, 'suspensiones del foro'),
            new PolicyListItemDTO(PolicyListSlot::Announced, 'se crea un tema del foro en una categoría que ella elija'),
        ];
    }
}
