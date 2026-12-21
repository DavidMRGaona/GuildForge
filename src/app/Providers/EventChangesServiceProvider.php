<?php

declare(strict_types=1);

namespace App\Providers;

use App\Application\EventChanges\Services\EventScheduleNoticesInterface;
use App\Infrastructure\EventChanges\EventScheduleNotices;
use App\Infrastructure\EventChanges\Observers\EventScheduleObserver;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use Illuminate\Support\ServiceProvider;

/**
 * Notices about a changed event (core#1027): an observer of every event raises the feeds' SEQUENCE
 * and hands changes of a published event to the notices, which tell whoever goes.
 */
final class EventChangesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Scoped: the quiet saves of a request or job never reach the next one
        $this->app->scoped(EventScheduleNoticesInterface::class, EventScheduleNotices::class);
    }

    public function boot(): void
    {
        EventModel::observe(EventScheduleObserver::class);
    }
}
