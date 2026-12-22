<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Analytics\DTOs\AnalyticsInstallationDTO;
use App\Application\Analytics\Services\AnalyticsConfigurationInterface;
use Illuminate\Console\Command;

/**
 * Whether this site measures its usage (core#942), with the same rule as the application:
 * exit 0 when on, 1 when off. Never prints the websites' ids.
 */
final class AnalyticsStatusCommand extends Command
{
    protected $signature = 'analytics:status';

    protected $description = 'Tell whether usage analytics is on (exit 0) or off (exit 1) for this site';

    public function handle(AnalyticsConfigurationInterface $configuration): int
    {
        $installation = $configuration->installation();

        if (! $installation instanceof AnalyticsInstallationDTO) {
            $this->line($configuration->isIncomplete()
                ? 'Usage analytics is off: a UMAMI_* setting is missing or invalid.'
                : 'Usage analytics is off: UMAMI_SCRIPT_URL and UMAMI_WEBSITE_ID are not set.');

            return self::FAILURE;
        }

        if (! $configuration->enabled()) {
            $this->line('Usage analytics is off: switched off in the panel ("Analítica"), or its settings cannot be read.');

            return self::FAILURE;
        }

        $panel = $configuration->measuresPanel() ? 'the panel too' : 'not the panel';
        $this->line("Usage analytics is on: the site sends to {$installation->hostOrigin()}, {$panel}.");

        return self::SUCCESS;
    }
}
