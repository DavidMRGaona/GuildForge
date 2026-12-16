<?php

declare(strict_types=1);

namespace App\Infrastructure\Analytics\Usage;

use App\Application\Analytics\DTOs\UsageEventDefinitionDTO;
use App\Application\Analytics\DTOs\UsagePropertyDTO;
use App\Domain\Analytics\Enums\UsageEventSource;

/**
 * The core's own usage events (core#943). The browser's tracker sends `core.page.viewed` with every
 * visit (Umami keeps no data on a visit); the filters and the site search send theirs (core#944).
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
                // Values of the closed lists each page declares (core#944)
                ['filter' => UsagePropertyDTO::text(), 'value' => UsagePropertyDTO::text()],
                UsageEventSource::Browser,
            ),
            new UsageEventDefinitionDTO(
                'core.search.performed',
                'Búsqueda en el sitio',
                [
                    'scope' => UsagePropertyDTO::text(),
                    'results_bucket' => UsagePropertyDTO::bucket(),
                    'length_bucket' => UsagePropertyDTO::bucket(),
                    // Already filtered and cut by the page (core#944): never one with `@` or many digits
                    'term' => UsagePropertyDTO::text(),
                ],
                UsageEventSource::Browser,
            ),
        ];
    }
}
