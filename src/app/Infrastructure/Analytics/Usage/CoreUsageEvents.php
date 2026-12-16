<?php

declare(strict_types=1);

namespace App\Infrastructure\Analytics\Usage;

use App\Application\Analytics\DTOs\UsageEventDefinitionDTO;
use App\Application\Analytics\DTOs\UsagePropertyDTO;
use App\Domain\Analytics\Enums\UsageEventSource;

/**
 * The core's own usage events (core#943). The browser's tracker sends `core.page.viewed` with every
 * visit (Umami keeps no data on a visit); the filters and the site search send theirs (core#944).
 * `core.*` events are the core's alone: the public `trackUsage()` refuses them.
 */
final class CoreUsageEvents
{
    /**
     * @return list<UsageEventDefinitionDTO>
     */
    public static function definitions(): array
    {
        return [
            new UsageEventDefinitionDTO(
                'core.page.viewed',
                'Página vista (acompaña a cada visita, con su módulo, página y público)',
                [],
                UsageEventSource::Browser,
            ),
            new UsageEventDefinitionDTO(
                'core.filter.applied',
                'Filtro aplicado en un listado',
                // Keys of the closed lists each page declares (core#944); `set` for an open value, `none` cleared
                ['filter' => UsagePropertyDTO::key(), 'value' => UsagePropertyDTO::key()],
                UsageEventSource::Browser,
            ),
            new UsageEventDefinitionDTO(
                'core.search.performed',
                'Búsqueda en el sitio',
                [
                    'scope' => UsagePropertyDTO::key(),
                    'results_bucket' => UsagePropertyDTO::bucket(),
                    // Characters of the query, in the search's own ranges (core#944)
                    'length_bucket' => UsagePropertyDTO::choice(['1-2', '3-5', '6-10', '11-20', '21+']),
                    // Already filtered and cut by the page (core#944); the catalogue drops it again with
                    // `@`, `://`, seven digits or a long word
                    'term' => UsagePropertyDTO::text(),
                ],
                UsageEventSource::Browser,
            ),
            ...self::featureEvents(),
        ];
    }

    /**
     * What the core's own features are used for (core#945). Never a text, a title, a person, an account
     * id or anything inside a conversation: closed values, counts in buckets and public identifiers.
     *
     * @return list<UsageEventDefinitionDTO>
     */
    private static function featureEvents(): array
    {
        return [
            new UsageEventDefinitionDTO('core.account.registered', 'Cuenta creada desde el registro'),
            new UsageEventDefinitionDTO(
                'core.auth.signed_in',
                'Inicio de sesión completado, en la web o en el panel',
                ['method' => UsagePropertyDTO::choice(['password', 'two_factor'])],
            ),
            new UsageEventDefinitionDTO(
                'core.profile.updated',
                'Perfil público guardado, con cuántas partes cambiaron',
                ['sections_changed_bucket' => UsagePropertyDTO::bucket()],
            ),
            new UsageEventDefinitionDTO(
                'core.proposal.submitted',
                'Propuesta enviada a revisión',
                ['content_type' => UsagePropertyDTO::choice(['events', 'articles'])],
            ),
            new UsageEventDefinitionDTO('core.push.subscribed', 'Navegador suscrito a los avisos push por la persona'),
            new UsageEventDefinitionDTO(
                'core.notice.opened',
                'Aviso abierto desde la campana o la lista (solo su categoría)',
                ['category' => UsagePropertyDTO::key()],
            ),
            new UsageEventDefinitionDTO(
                'core.conversation.started',
                'Conversación privada empezada (sin la conversación ni quién participa)',
                ['kind' => UsagePropertyDTO::choice(['free', 'context'])],
            ),
            new UsageEventDefinitionDTO('core.contact.sent', 'Mensaje enviado desde el formulario de contacto'),
            new UsageEventDefinitionDTO(
                'core.knowledge.guide_viewed',
                'Guía de ayuda abierta',
                ['guide_id' => UsagePropertyDTO::key()],
            ),
            new UsageEventDefinitionDTO(
                'core.calendar.added',
                'Elegido un destino de «Añadir al calendario»',
                ['target' => UsagePropertyDTO::choice(['google', 'outlook', 'ics'])],
                UsageEventSource::Browser,
            ),
        ];
    }
}
