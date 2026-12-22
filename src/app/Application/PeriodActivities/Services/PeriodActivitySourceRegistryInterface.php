<?php

declare(strict_types=1);

namespace App\Application\PeriodActivities\Services;

use App\Application\PeriodActivities\DTOs\PeriodActivitySourceRegistrationDTO;

/**
 * The period activity source classes the core and the modules registered (core#1021), never
 * instances: the reader builds and checks each one when it is asked, so no source carries one
 * request's state into another and a passing failure does not last until a worker restarts.
 */
interface PeriodActivitySourceRegistryInterface
{
    /**
     * @param  string  $class  class or container id of a PeriodActivitySourceInterface
     * @param  string|null  $module  owner; null for the core
     */
    public function register(string $class, ?string $module = null): void;

    /**
     * @param  array<string>  $classes
     */
    public function registerMany(array $classes, ?string $module = null): void;

    /** The module's hook threw: it may offer sources, and nobody can tell which */
    public function markUnreadable(string $module): void;

    /**
     * Sorted by class and module.
     *
     * @return list<PeriodActivitySourceRegistrationDTO>
     */
    public function all(): array;

    /**
     * Modules marked as unreadable, sorted.
     *
     * @return list<string>
     */
    public function unreadableModules(): array;
}
