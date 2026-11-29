<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Application\Navigation\Services\RouteRegistryInterface;
use App\Infrastructure\Knowledge\Rendering\ActionLinkResolver;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Resources\Resource;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Throwable;

/**
 * Pages a guide's button can open: the website pages offered for the menu and the panel's pages and
 * lists. Only named routes without required parameters, which is what a guide button can resolve.
 */
final class KnowledgeActionTargets
{
    /**
     * @return array<string, array<string, string>> group label => [target => label]
     */
    public static function grouped(): array
    {
        return array_filter([
            (string) __('filament.knowledge_guides.blocks.action.site_pages') => self::sitePages(),
            (string) __('filament.knowledge_guides.blocks.action.panel_pages') => self::panelPages(),
        ]);
    }

    /**
     * The target as the editor lists it today: a button saved before its page joined a cluster
     * keeps the old route name, which still works for readers (ClusteredPageRedirects).
     */
    public static function canonical(string $target): string
    {
        try {
            return ClusteredPageRedirects::currentRouteName(self::adminPanel(), $target) ?? $target;
        } catch (Throwable $e) {
            report($e);

            return $target;
        }
    }

    public static function label(string $target): ?string
    {
        $target = self::canonical($target);

        foreach (self::grouped() as $options) {
            if (isset($options[$target])) {
                return $options[$target];
            }
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    private static function sitePages(): array
    {
        $pages = [];
        foreach (resolve(RouteRegistryInterface::class)->getAvailableRoutes() as $target => $label) {
            // "route:slug" entries carry a required parameter, which a guide button cannot pass
            if (! str_contains($target, ':') && self::resolvable($target)) {
                $pages[$target] = $label;
            }
        }
        asort($pages, SORT_NATURAL | SORT_FLAG_CASE);

        return $pages;
    }

    /**
     * @return array<string, string>
     */
    private static function panelPages(): array
    {
        $pages = [];

        try {
            $panel = self::adminPanel();

            /** @var class-string<Page> $page */
            foreach ($panel->getPages() as $page) {
                $route = $page::getRouteName($panel);
                if (self::resolvable($route)) {
                    $pages[$route] = PlainLabel::of($page::getNavigationLabel());
                }
            }

            /** @var class-string<resource> $resource */
            foreach ($panel->getResources() as $resource) {
                $route = $resource::getRouteBaseName($panel).'.index';
                if (self::resolvable($route)) {
                    $pages[$route] = PlainLabel::of($resource::getNavigationLabel());
                }
            }
        } catch (Throwable $e) {
            report($e);
        }

        asort($pages, SORT_NATURAL | SORT_FLAG_CASE);

        return $pages;
    }

    /**
     * Both callers catch and report it: without the panel there are no panel pages to offer.
     */
    private static function adminPanel(): Panel
    {
        return Filament::getPanel('admin') ?? throw new RuntimeException('The admin panel is not registered.');
    }

    private static function resolvable(string $routeName): bool
    {
        $route = Route::getRoutes()->getByName($routeName);

        return $route !== null && ! ActionLinkResolver::hasRequiredParameters($route);
    }
}
