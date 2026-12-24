<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\EventParticipants;

use App\Application\EventParticipants\Services\EventParticipantSourceRegistryInterface;
use App\Infrastructure\EventParticipants\EventParticipantSourceRegistry;
use Tests\Support\EventParticipants\FakeEventParticipantSource;
use Tests\Support\EventParticipants\SecondFakeEventParticipantSource;
use Tests\TestCase;

final class EventParticipantSourceRegistryTest extends TestCase
{
    public function test_the_registry_is_one_for_the_whole_process(): void
    {
        $registry = $this->app->make(EventParticipantSourceRegistryInterface::class);

        $this->app->forgetScopedInstances();
        $this->assertSame($registry, $this->app->make(EventParticipantSourceRegistryInterface::class));
    }

    public function test_sources_are_kept_with_their_module_and_listed_in_a_stable_order(): void
    {
        $registry = new EventParticipantSourceRegistry;

        $registry->registerMany([SecondFakeEventParticipantSource::class], 'game-tables');
        $registry->register(FakeEventParticipantSource::class);

        $this->assertSame([
            FakeEventParticipantSource::class => null,
            SecondFakeEventParticipantSource::class => 'game-tables',
        ], $registry->all());
    }

    public function test_a_module_is_unregistered_and_the_registry_cleared(): void
    {
        $registry = new EventParticipantSourceRegistry;
        $registry->register(SecondFakeEventParticipantSource::class, 'game-tables');
        $registry->register(FakeEventParticipantSource::class, 'event-registrations');

        $registry->unregisterModule('game-tables');
        $this->assertSame([FakeEventParticipantSource::class => 'event-registrations'], $registry->all());

        $registry->clear();
        $this->assertSame([], $registry->all());
    }

    public function test_it_tells_a_module_that_offers_no_source_from_one_nobody_asked(): void
    {
        $registry = new EventParticipantSourceRegistry;
        $registry->markWithoutSources('newsletter');
        $registry->markUnreadable('tournaments');
        $registry->markUnreadable('forum');

        $this->assertTrue($registry->isWithoutSources('newsletter'));
        $this->assertFalse($registry->isWithoutSources('game-tables'));
        $this->assertFalse($registry->isWithoutSources('forum'));
        $this->assertSame(['forum', 'tournaments'], $registry->unreadableModules());

        // Whoever registers a source has something to say, whatever was said before
        $registry->register(FakeEventParticipantSource::class, 'newsletter');
        $this->assertFalse($registry->isWithoutSources('newsletter'));

        $registry->unregisterModule('forum');
        $this->assertSame(['tournaments'], $registry->unreadableModules());
        $registry->clear();
        $this->assertSame([], $registry->unreadableModules());
    }
}
