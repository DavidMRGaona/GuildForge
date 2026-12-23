<?php

declare(strict_types=1);

namespace App\Providers;

use App\Application\EventChanges\Services\EventScheduleNoticesInterface;
use App\Application\EventParticipants\Services\EventParticipantsInterface;
use App\Infrastructure\EventChanges\EventScheduleNoticeDelivery;
use App\Infrastructure\EventChanges\EventScheduleNotices;
use App\Infrastructure\EventChanges\Observers\EventScheduleObserver;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Support\Facades\Cache;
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
        $this->app->bind(EventScheduleNoticeDelivery::class, static fn ($app): EventScheduleNoticeDelivery => new EventScheduleNoticeDelivery(
            $app->make(EventParticipantsInterface::class),
            new DailyWarnings(EventScheduleNoticeDelivery::WARNING_PREFIX, static fn () => Cache::store()),
        ));
    }

    public function boot(): void
    {
        EventModel::observe(EventScheduleObserver::class);
    }
}
