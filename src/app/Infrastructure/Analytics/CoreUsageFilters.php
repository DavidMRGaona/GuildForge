<?php

declare(strict_types=1);

namespace App\Infrastructure\Analytics;

use App\Application\Analytics\DTOs\UsageFilterDTO;
use App\Application\Services\TagQueryServiceInterface;

/**
 * The filters of the core's own pages (core#944). Tags are data: the list is the slugs of the tags
 * the page offers, read only when that page is built. The «unread» filter of the notices page is
 * declared too, though the page is never measured (`/avisos` is excluded), so it only holds its
 * place for the day it is.
 */
final class CoreUsageFilters
{
    /**
     * @return list<UsageFilterDTO>
     */
    public static function all(): array
    {
        return [
            UsageFilterDTO::fromData('tag', 'Events/Index', self::tagSlugs('events')),
            UsageFilterDTO::fromData('tag', 'Articles/Index', self::tagSlugs('articles')),
            UsageFilterDTO::fromData('tag', 'Gallery/Index', self::tagSlugs('galleries')),
            UsageFilterDTO::closed('unread', 'Notifications/Index', ['on']),
            UsageFilterDTO::closed('only_mine', 'Calendar/Index', ['on']),
        ];
    }

    /**
     * @return \Closure(): list<string>
     */
    private static function tagSlugs(string $type): \Closure
    {
        return static fn (): array => array_values(array_map(
            static fn ($tag): string => $tag->slug,
            app(TagQueryServiceInterface::class)->getByType($type),
        ));
    }
}
