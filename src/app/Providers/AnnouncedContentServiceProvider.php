<?php

declare(strict_types=1);

namespace App\Providers;

use App\Application\AnnouncedContent\Services\AnnouncedContentInterface;
use App\Application\AnnouncedContent\Services\AnnouncedContentSourceRegistryInterface;
use App\Application\Modules\Services\InactiveModulesInterface;
use App\Infrastructure\AnnouncedContent\AnnouncedContentReader;
use App\Infrastructure\AnnouncedContent\AnnouncedContentSourceRegistry;
use App\Infrastructure\Support\DailyWarnings;
use App\Modules\ModuleLoader;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\ServiceProvider;

/**
 * Whether something announced can still be announced (core#1169): modules that announce answer for
 * it, modules that send announcements ask through one reader. The registry is a singleton the modules
 * fill while they boot; the reader is scoped, so the warnings it remembers in memory last one request
 * or job (the cache keeps them apart for a day). The core announces nothing of its own this way.
 */
final class AnnouncedContentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AnnouncedContentSourceRegistryInterface::class, AnnouncedContentSourceRegistry::class);
        $this->app->scoped(AnnouncedContentInterface::class, static fn ($app): AnnouncedContentReader => new AnnouncedContentReader(
            $app->make(AnnouncedContentSourceRegistryInterface::class),
            $app,
            new DailyWarnings(AnnouncedContentReader::WARNING_PREFIX, static fn () => Cache::store()),
            $app->make(InactiveModulesInterface::class),
            $app->make(ModuleLoader::class),
        ));
    }
}
