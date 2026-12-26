<?php

declare(strict_types=1);

namespace App\Infrastructure\PeriodTotals;

use App\Application\Modules\Services\InactiveModulesInterface;
use App\Application\PeriodSources\DTOs\PeriodSourceRegistrationDTO;
use App\Application\PeriodTotals\Contracts\PeriodTotalsSourceInterface;
use App\Application\PeriodTotals\DTOs\PeriodTotalDTO;
use App\Application\PeriodTotals\DTOs\PeriodTotalsResultDTO;
use App\Application\PeriodTotals\DTOs\PeriodTotalsSourceResultDTO;
use App\Application\PeriodTotals\Services\PeriodTotalsInterface;
use App\Application\PeriodTotals\Services\PeriodTotalsSourceRegistryInterface;
use App\Domain\PeriodActivities\ValueObjects\ActivityPeriod;
use App\Domain\PeriodTotals\Exceptions\InvalidPeriodTotalException;
use App\Infrastructure\PeriodSources\PeriodSourcesReader;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Contracts\Container\Container;
use Throwable;

/**
 * Asks every period totals source and checks what it answers (core#1333), failing closed per
 * source: one wrong total refuses the whole answer, since the rest would read as all there was.
 * Which sources can be asked is decided by PeriodSourcesReader.
 *
 * @extends PeriodSourcesReader<PeriodTotalsSourceInterface>
 */
final readonly class PeriodTotalsReader extends PeriodSourcesReader implements PeriodTotalsInterface
{
    public const string WARNING_PREFIX = 'period_totals:warned:';

    public function __construct(
        PeriodTotalsSourceRegistryInterface $registry,
        Container $container,
        DailyWarnings $warnings,
        InactiveModulesInterface $modules,
    ) {
        parent::__construct($registry, $container, $warnings, $modules);
    }

    public function totals(ActivityPeriod $period): PeriodTotalsResultDTO
    {
        $reading = $this->readSources(
            fn (PeriodSourceRegistrationDTO $registration, PeriodTotalsSourceInterface $source, string $type): ?array => $this->ask($registration, $source, $type, $period),
        );

        return new PeriodTotalsResultDTO(
            array_map(static fn (array $source): PeriodTotalsSourceResultDTO => $source['answer'] === null
                ? PeriodTotalsSourceResultDTO::failed($source['type'], $source['label'])
                : PeriodTotalsSourceResultDTO::read($source['type'], $source['label'], $source['answer']), $reading->sources),
            $reading->unavailableModules,
            $reading->modulesUnreadable,
            $reading->inactiveModules,
            $reading->uninstalledModules,
        );
    }

    protected function contract(): string
    {
        return PeriodTotalsSourceInterface::class;
    }

    protected function warningMessage(): string
    {
        return 'Period totals could not be read from a source';
    }

    /**
     * What the source answers for the period, or null (warned) when anything in it is wrong.
     *
     * @return list<PeriodTotalDTO>|null
     */
    private function ask(PeriodSourceRegistrationDTO $registration, PeriodTotalsSourceInterface $source, string $type, ActivityPeriod $period): ?array
    {
        try {
            $totals = $source->totals($period);
        } catch (Throwable $exception) {
            $this->warn($registration, $exception instanceof InvalidPeriodTotalException ? $exception->rule->value : 'threw', $type, $exception::class);

            return null;
        }

        $problem = $this->problemOf($totals);
        if ($problem !== null) {
            $this->warn($registration, $problem, $type);

            return null;
        }

        return $totals;
    }

    /**
     * Why the answer is refused, or null when it is right. Read as mixed: a module may answer
     * anything, whatever its PHPDoc says.
     */
    private function problemOf(mixed $totals): ?string
    {
        if (! is_array($totals) || ! array_is_list($totals) || ! array_all($totals, static fn (mixed $total): bool => $total instanceof PeriodTotalDTO)) {
            return 'broke_contract';
        }

        // Nothing there was is a 0 with its name; nothing said would leave a hole nobody sees
        if ($totals === []) {
            return 'no_totals';
        }

        return count(array_unique(array_column($totals, 'key'))) === count($totals) ? null : 'repeated_key';
    }
}
