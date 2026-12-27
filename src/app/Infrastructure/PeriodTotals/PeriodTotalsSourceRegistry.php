<?php

declare(strict_types=1);

namespace App\Infrastructure\PeriodTotals;

use App\Application\PeriodTotals\Services\PeriodTotalsSourceRegistryInterface;
use App\Infrastructure\PeriodSources\PeriodSourceRegistry;

final class PeriodTotalsSourceRegistry extends PeriodSourceRegistry implements PeriodTotalsSourceRegistryInterface {}
