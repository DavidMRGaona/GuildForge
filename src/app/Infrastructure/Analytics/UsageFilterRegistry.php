<?php

declare(strict_types=1);

namespace App\Infrastructure\Analytics;

use App\Application\Analytics\DTOs\UsageFilterDTO;
use App\Application\Analytics\Services\UsageFilterRegistryInterface;
use App\Domain\Analytics\ValueObjects\UsageFilterRule;
use App\Infrastructure\Support\DailyWarnings;
use Throwable;

/**
 * The declared filters of every page (core#944), kept by page. Declarations are plain data: only
 * the page being built resolves the values of its filters, and a closure that fails or answers
 * with something that is not a list drops that filter alone (so nothing is sent for it), warned
 * once a day with the filter's page, key and module, never what the closure said.
 */
final class UsageFilterRegistry implements UsageFilterRegistryInterface
{
    public const string WARNING_PREFIX = 'analytics:filters:warned:';

    /** @var array<string, array<string, list<array{filter: UsageFilterDTO, module: string}>>> page => key => declarations */
    private array $declared = [];

    public function __construct(private readonly DailyWarnings $warnings) {}

    public function registerMany(array $filters, string $module = 'core'): void
    {
        foreach ($filters as $filter) {
            $this->declared[$filter->page][$filter->key][] = ['filter' => $filter, 'module' => $module];
        }
    }

    public function forPage(string $component): array
    {
        $filters = [];

        foreach ($this->declared[$component] ?? [] as $key => $declarations) {
            if (count($declarations) > 1) {
                // Both are left out: which one is right is not for the core to guess
                $this->warnings->warn(
                    'duplicate:'.$component.':'.$key,
                    'Two usage filters share a page and key; neither is sent.',
                    ['page' => $component, 'filter' => $key],
                );

                continue;
            }

            $declaration = $declarations[0];
            $values = $declaration['filter']->values;

            if ($values === null) {
                $filters[$key] = null;

                continue;
            }

            try {
                $list = is_array($values) ? $values : $values();
                $isList = array_is_list($list);
            } catch (Throwable $e) {
                $this->warnings->warn(
                    'values:'.$component.':'.$key,
                    'The values of a usage filter could not be read; it is not sent.',
                    ['page' => $component, 'filter' => $key, 'module' => $declaration['module'], 'exception' => $e::class],
                );

                continue;
            }

            if (! $isList) {
                $this->warnings->warn(
                    'shape:'.$component.':'.$key,
                    'The values of a usage filter are not a list; it is not sent.',
                    ['page' => $component, 'filter' => $key, 'module' => $declaration['module']],
                );

                continue;
            }

            $filters[$key] = UsageFilterRule::cleanValues($list);
        }

        return $filters;
    }
}
