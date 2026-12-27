<?php

declare(strict_types=1);

namespace App\Application\PeriodSources\Contracts;

/**
 * What every source a module offers for the reports of a period has in common (core#1333): what it
 * is and what it is called. Modules never implement it on its own but one of the contracts that
 * extend it: PeriodActivitySourceInterface (activities, one by one) or PeriodTotalsSourceInterface
 * (only figures).
 */
interface PeriodSourceInterface
{
    /**
     * `<module>.<thing>` (`core.` for the core): the module name, a dot and a name in snake_case or
     * kebab-case. Consumers store it: it never changes.
     */
    public function type(): string;

    /** Translated plural name of what it reports: «Partidas» */
    public function label(): string;
}
