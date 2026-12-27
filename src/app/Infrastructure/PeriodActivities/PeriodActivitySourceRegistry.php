<?php

declare(strict_types=1);

namespace App\Infrastructure\PeriodActivities;

use App\Application\PeriodActivities\Services\PeriodActivitySourceRegistryInterface;
use App\Infrastructure\PeriodSources\PeriodSourceRegistry;

final class PeriodActivitySourceRegistry extends PeriodSourceRegistry implements PeriodActivitySourceRegistryInterface {}
