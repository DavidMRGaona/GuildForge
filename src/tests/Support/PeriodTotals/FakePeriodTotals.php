<?php

declare(strict_types=1);

namespace Tests\Support\PeriodTotals;

use App\Application\PeriodTotals\DTOs\PeriodTotalDTO;
use App\Application\PeriodTotals\DTOs\PeriodTotalsResultDTO;
use App\Application\PeriodTotals\DTOs\PeriodTotalsSourceResultDTO;
use App\Application\PeriodTotals\PeriodTotalsAnswerRule;
use App\Application\PeriodTotals\Services\PeriodTotalsInterface;
use App\Application\Support\OneLineText;
use App\Domain\PeriodActivities\ValueObjects\ActivityPeriod;
use App\Domain\SiteBlocks\ValueObjects\SiteBlockKey;
use LogicException;

/**
 * What a consumer of period totals reads in its tests (core#1333), without any source: bind it as
 * PeriodTotalsInterface and say what each source answers. It gives the same figures whatever the
 * period, and keeps the periods it was asked about. What the core never answers (no totals, a key
 * twice, a type or a name that is not one) it refuses with a LogicException.
 *
 *     $totals = new FakePeriodTotals;
 *     $totals->read('forum.activity', 'Foro', [new PeriodTotalDTO('posts', 'Mensajes', 412)]);
 *     $totals->failed('surveys.survey', 'Encuestas');
 *     $totals->unavailable('venue-bookings');
 *     $this->app->instance(PeriodTotalsInterface::class, $totals);
 */
final class FakePeriodTotals implements PeriodTotalsInterface
{
    /** @var list<ActivityPeriod> */
    public array $asked = [];

    /** @var array<string, PeriodTotalsSourceResultDTO> */
    private array $sources = [];

    /** @var array<string, true> */
    private array $unavailable = [];

    private bool $modulesUnreadable = false;

    /** @var array<string, true> */
    private array $inactive = [];

    /** @var array<string, true> */
    private array $uninstalled = [];

    /**
     * @param  non-empty-list<PeriodTotalDTO>  $totals
     */
    public function read(string $type, string $label, array $totals): self
    {
        $problem = PeriodTotalsAnswerRule::problemOf($totals);
        if ($problem !== null) {
            throw new LogicException(sprintf('The core never answers these totals of %s: %s.', $type, $problem));
        }

        $this->sources[$type] = PeriodTotalsSourceResultDTO::read($type, $this->label($type, $label), $totals);

        return $this;
    }

    public function failed(string $type, string $label): self
    {
        $this->sources[$type] = PeriodTotalsSourceResultDTO::failed($type, $this->label($type, $label));

        return $this;
    }

    /** A module with a source that cannot even be asked, or enabled and not loaded */
    public function unavailable(string $module): self
    {
        $this->unavailable[$module] = true;

        return $this;
    }

    /** An installed module that is disabled or incompatible: its types are missing */
    public function inactive(string $module): self
    {
        $this->inactive[$module] = true;

        return $this;
    }

    /** A module uninstalled leaving its data, by the name people read: its types are missing */
    public function uninstalled(string $label): self
    {
        $this->uninstalled[$label] = true;

        return $this;
    }

    /** Which modules should be running cannot be read: no type is missing */
    public function modulesUnreadable(): self
    {
        $this->modulesUnreadable = true;

        return $this;
    }

    public function totals(ActivityPeriod $period): PeriodTotalsResultDTO
    {
        $this->asked[] = $period;
        ksort($this->sources);
        ksort($this->unavailable);
        ksort($this->inactive);
        ksort($this->uninstalled);

        return new PeriodTotalsResultDTO(
            array_values($this->sources),
            array_keys($this->unavailable),
            $this->modulesUnreadable,
            array_keys($this->inactive),
            array_keys($this->uninstalled),
        );
    }

    /** The name as the core gives it, once the type is known to be one */
    private function label(string $type, string $label): string
    {
        $label = OneLineText::of($label, PeriodTotalDTO::LABEL_MAX_LENGTH);

        return SiteBlockKey::tryFrom($type) instanceof SiteBlockKey && $label !== ''
            ? $label
            : throw new LogicException(sprintf('The core never answers a source of type "%s" named "%s".', $type, $label));
    }
}
