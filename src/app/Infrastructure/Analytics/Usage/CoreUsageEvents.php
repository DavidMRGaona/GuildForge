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
        ];
    }
}
