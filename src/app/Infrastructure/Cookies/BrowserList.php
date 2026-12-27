<?php

declare(strict_types=1);

namespace App\Infrastructure\Cookies;

use App\Application\Analytics\Services\AnalyticsConfigurationInterface;
use App\Application\Cookies\DTOs\DeclaredBrowserStorageDTO;
use App\Application\Cookies\DTOs\DeclaredCookieDTO;
use App\Application\Cookies\Services\BrowserStorageRegistryInterface;
use App\Application\Cookies\Services\CookieDeclarationRegistryInterface;
use App\Application\Modules\Services\InactiveModulesInterface;
use App\Application\Realtime\Services\RealtimeConfigurationInterface;
use App\Application\Services\SiteBrandingServiceInterface;
use App\Application\WebPush\Services\WebPushConfigurationInterface;
use App\Domain\Cookies\Enums\BrowserStorageKind;
use App\Modules\ModuleLoader;
use Illuminate\Contracts\Container\Container;
use Throwable;

/**
 * Everything the site may keep in a visitor's browser now (core#1307): the cookies declared by the core and
 * the running modules, and what goes in the browser's storage. It answers the whole list or throws: a
 * module that should be running and is not, or a declaration that fails, would leave its own out in silence.
 *
 * @internal
 */
final readonly class BrowserList
{
    public function __construct(
        private Container $container,
    ) {}

    /**
     * @return list<DeclaredCookieDTO>
     *
     * @throws BrowserListUnavailableException
     */
    public function cookies(): array
    {
        return $this->whole(CookieDeclarationRegistryInterface::class, function (): array {
            $cookies = [];

            foreach ($this->container->make(CookieDeclarationRegistryInterface::class)->all() as $cookie) {
                $cookies[$cookie->name] = $cookie;
            }

            $site = $this->container->make(SiteBrandingServiceInterface::class)->siteName();

            foreach ($this->runningModules() as $module) {
                foreach (ModuleReserves::cookiesOf($module, $site) as $cookie) {
                    $cookies[$cookie->name] ??= $cookie;
                }
            }

            // Nobody asks for the choice, so the cookies that need it are never set (core#1307)
            if ($this->container->make(ConsentModule::class)->name() === null) {
                $cookies = array_filter($cookies, static fn (DeclaredCookieDTO $cookie): bool => $cookie->categorySlug === CoreCookies::CATEGORY);
            }

            // By name: the order modules declare them in follows the order they are loaded, which changes when one is
            // turned off and on again, and the cookie policy would get a new version for nothing (core#1286)
            ksort($cookies);

            return array_values($cookies);
        });
    }

    /**
     * @return list<DeclaredBrowserStorageDTO>
     *
     * @throws BrowserListUnavailableException
     */
    public function storage(): array
    {
        return $this->whole(BrowserStorageRegistryInterface::class, function (): array {
            $registry = $this->container->make(BrowserStorageRegistryInterface::class);
            $storage = $this->ofTheCore();

            foreach ($this->runningModules() as $module) {
                $declared = $registry->of($module);
                array_push($storage, ...($declared === [] ? ModuleReserves::storageOf($module) : $declared));
            }

            return $storage;
        });
    }

    /**
     * What the core's own pages keep, and the libraries they load (Inertia, pusher-js and Filament).
     * BrowserStorageKeysTest fails when a file of the core or of Filament uses a key that is not known, and
     * browserStorageLibraries.spec.ts when a library of the site's pages starts keeping something.
     *
     * @return list<DeclaredBrowserStorageDTO>
     */
    private function ofTheCore(): array
    {
        $local = BrowserStorageKind::Local;
        $session = BrowserStorageKind::Session;
        $storage = [
            $this->item('themeMode', 'theme', $local),
            $this->item('mail-preferences-view', 'mail_preferences_view', $local),
            $this->item('inertiaLocationVisit', 'page_reload', $session),
            // Inertia::encryptHistory(), on the pages of private messages
            $this->item('historyKey', 'private_history', $session),
            $this->item('filament:*', 'panel', $local),
            $this->item('filament.notifications.redirect', 'panel_notices', $session),
        ];

        if ($this->container->make(WebPushConfigurationInterface::class)->enabled()) {
            $storage[] = $this->item('webPush.synced:*', 'web_push', $session);
        }

        if ($this->container->make(RealtimeConfigurationInterface::class)->enabled()) {
            $storage[] = $this->item('pusherTransport*', 'realtime', $local);
        }

        if ($this->container->make(AnalyticsConfigurationInterface::class)->enabled()) {
            $storage[] = $this->item('usage-analytics-errors', 'usage_errors', $session);
            $storage[] = $this->item('usage-searches-seen', 'usage_searches', $session);
        }

        return $storage;
    }

    private function item(string $name, string $purpose, BrowserStorageKind $kind): DeclaredBrowserStorageDTO
    {
        return new DeclaredBrowserStorageDTO($name, (string) __('cookies.storage.'.$purpose), $kind);
    }

    /**
     * @return list<string> by name, so the order is the same every time
     */
    private function runningModules(): array
    {
        $modules = array_values($this->container->make(ModuleLoader::class)->loadedModules());
        sort($modules);

        return $modules;
    }

    /**
     * @template T
     *
     * @param  class-string  $registry
     * @param  callable(): list<T>  $list
     * @return list<T>
     */
    private function whole(string $registry, callable $list): array
    {
        try {
            $broken = $this->container->make(InactiveModulesInterface::class)->read()->broken;
            $items = $broken === [] ? $list() : [];
        } catch (Throwable $exception) {
            // The container keeps a singleton whose declarations failed half-way: the next one would answer with part of them
            app()->forgetInstance($registry);

            throw new BrowserListUnavailableException('failed', exceptionClass: $exception::class);
        }

        if ($broken !== []) {
            throw new BrowserListUnavailableException('modules_not_loaded', $broken);
        }

        return $items;
    }
}
