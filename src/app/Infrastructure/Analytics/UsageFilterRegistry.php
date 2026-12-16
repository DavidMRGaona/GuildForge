<?php

declare(strict_types=1);

namespace App\Infrastructure\Analytics;

use App\Application\Analytics\DTOs\UsageFilterDTO;
use App\Application\Analytics\Services\UsageFilterRegistryInterface;
use App\Domain\Analytics\ValueObjects\UsageFilterRule;
use App\Infrastructure\Support\DailyWarnings;
use Closure;
use Illuminate\Contracts\Cache\Repository as Cache;
use Throwable;

/**
 * The declared filters of every page (core#944), kept by page. Declarations are plain data: only
 * the page being built resolves the values of its filters, and a closure that fails or answers
 * with something that is not a list drops that filter alone (so nothing is sent for it), warned
 * once a day with the filter's page, key and module, never what the closure said.
 *
 * Who may declare what: the core any page; a module only pages whose component starts with one of
 * its own page prefixes (what is not its own is left out and warned). The core's declaration of a
 * page and key always stands: nobody else can switch it off by declaring the same key. A page keeps
 * at most MAX_PER_PAGE filters. The values read from data are kept in the cache for a few minutes,
 * so a measured page does not run its queries on every request; a new value is sent as `set` until
 * then.
 */
final class UsageFilterRegistry implements UsageFilterRegistryInterface
{
    public const string WARNING_PREFIX = 'analytics:filters:warned:';

    public const string CACHE_PREFIX = 'analytics:filters:values:';

    public const int CACHE_SECONDS = 300;

    public const int MAX_PER_PAGE = 10;

    private const string CORE = 'core';

    /** @var array<string, array<string, list<array{filter: UsageFilterDTO, module: string}>>> page => key => declarations */
    private array $declared = [];

    /**
     * @param  Closure(): Cache  $cache  asked for only when a page's values are read
     */
    public function __construct(
        private readonly DailyWarnings $warnings,
        private readonly Closure $cache,
    ) {}

    public function registerMany(array $filters, string $module = self::CORE, ?array $pagePrefixes = null): void
    {
        foreach ($filters as $filter) {
            if ($module !== self::CORE && ! $this->owns($pagePrefixes ?? [], $filter->page)) {
                $this->warnings->warn(
                    'foreign:'.$module.':'.$filter->page.':'.$filter->key,
                    'A module declared a usage filter on a page that is not its own; it is not sent.',
                    ['module' => $module, 'page' => $filter->page, 'filter' => $filter->key],
                );

                continue;
            }

            $this->declared[$filter->page][$filter->key][] = ['filter' => $filter, 'module' => $module];
        }
    }

    public function forPage(string $component): array
    {
        $filters = [];

        foreach ($this->declared[$component] ?? [] as $key => $declarations) {
            $declaration = $this->winner($component, $key, $declarations);
            if ($declaration === null) {
                continue;
            }

            if (count($filters) >= self::MAX_PER_PAGE) {
                $this->warnings->warn(
                    'many:'.$component,
                    'A page declares more usage filters than are kept; the rest are not sent.',
                    ['page' => $component, 'limit' => self::MAX_PER_PAGE],
                );

                break;
            }

            $values = $declaration['filter']->values;
            if ($values === null) {
                $filters[$key] = null;

                continue;
            }

            $list = is_array($values) ? UsageFilterRule::cleanValues($values) : $this->valuesFromData($component, $key, $values, $declaration['module']);
            if ($list !== null) {
                $filters[$key] = $list;
            }
        }

        return $filters;
    }

    /**
     * The declaration that stands: the core's if it made one, else the only one. Two from modules
     * (or two of the core's) are both left out: which one is right is not for the core to guess.
     *
     * @param  list<array{filter: UsageFilterDTO, module: string}>  $declarations
     * @return array{filter: UsageFilterDTO, module: string}|null
     */
    private function winner(string $component, string $key, array $declarations): ?array
    {
        $core = array_values(array_filter($declarations, static fn (array $declaration): bool => $declaration['module'] === self::CORE));
        $standing = $core === [] ? $declarations : $core;

        if (count($standing) === 1) {
            return $standing[0];
        }

        $this->warnings->warn(
            'duplicate:'.$component.':'.$key,
            'Two usage filters share a page and key; neither is sent.',
            ['page' => $component, 'filter' => $key],
        );

        return null;
    }

    /**
     * @param  Closure(): array<mixed>  $read
     * @return list<string>|null null when the values cannot be read
     */
    private function valuesFromData(string $component, string $key, Closure $read, string $module): ?array
    {
        $cacheKey = self::CACHE_PREFIX.sha1($component.'|'.$key);

        try {
            $kept = ($this->cache)()->get($cacheKey);
            if (is_array($kept) && array_is_list($kept)) {
                return UsageFilterRule::cleanValues($kept);
            }
        } catch (Throwable) {
            // Without a cache the closure runs every time
        }

        try {
            $list = $read();
            $isList = array_is_list($list);
        } catch (Throwable $e) {
            $this->warnings->warn(
                'values:'.$component.':'.$key,
                'The values of a usage filter could not be read; it is not sent.',
                ['page' => $component, 'filter' => $key, 'module' => $module, 'exception' => $e::class],
            );

            return null;
        }

        if (! $isList) {
            $this->warnings->warn(
                'shape:'.$component.':'.$key,
                'The values of a usage filter are not a list; it is not sent.',
                ['page' => $component, 'filter' => $key, 'module' => $module],
            );

            return null;
        }

        $clean = UsageFilterRule::cleanValues($list);

        try {
            ($this->cache)()->put($cacheKey, $clean, self::CACHE_SECONDS);
        } catch (Throwable) {
            // Kept for the next request only when the cache works
        }

        return $clean;
    }

    /**
     * @param  list<string>  $prefixes
     */
    private function owns(array $prefixes, string $component): bool
    {
        $slash = strpos($component, '/');
        $first = $slash === false ? $component : substr($component, 0, $slash);

        return in_array($first, $prefixes, true);
    }
}
