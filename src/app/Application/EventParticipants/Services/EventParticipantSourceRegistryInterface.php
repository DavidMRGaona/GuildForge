<?php

declare(strict_types=1);

namespace App\Application\EventParticipants\Services;

use App\Application\EventParticipants\Contracts\EventParticipantSourceInterface;

/**
 * The participant source classes modules registered, never instances: the reader builds each one
 * when it is asked, so no source carries one request's state into another.
 */
interface EventParticipantSourceRegistryInterface
{
    /**
     * @param  class-string<EventParticipantSourceInterface>  $sourceClass
     */
    public function register(string $sourceClass, ?string $module = null): void;

    /**
     * @param  array<class-string<EventParticipantSourceInterface>>  $sourceClasses
     */
    public function registerMany(array $sourceClasses, ?string $module = null): void;

    /**
     * Every registered class with its module (null for the core), sorted by class.
     *
     * @return array<class-string<EventParticipantSourceInterface>, ?string>
     */
    public function all(): array;

    /** The module's hook was read and offers no source: if it breaks later, nobody is missing (core#1202) */
    public function markWithoutSources(string $module): void;

    /**
     * Whether the module said it offers no source. False for one whose hook was never read or threw:
     * nobody knows whether people take part in events through it.
     */
    public function isWithoutSources(string $module): bool;

    /** The module's hook threw: it may offer sources, and nobody can tell which (core#1202) */
    public function markUnreadable(string $module): void;

    /**
     * @return list<string> sorted
     */
    public function unreadableModules(): array;

    public function unregisterModule(string $module): void;

    public function clear(): void;
}
