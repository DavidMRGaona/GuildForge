<?php

declare(strict_types=1);

namespace App\Application\PeriodSources\Services;

use App\Application\PeriodSources\DTOs\PeriodSourceRegistrationDTO;

/**
 * The classes the core and the modules registered as sources of one period contract, never
 * instances: the reader builds and checks each one when it is asked, so no source carries one
 * request's state into another and a passing failure does not last until a worker restarts.
 *
 * Each contract has a registry of its own, which extends this one.
 */
interface PeriodSourceRegistryInterface
{
    /**
     * @param  string  $class  class or container id of a source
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
     * @return list<PeriodSourceRegistrationDTO>
     */
    public function all(): array;

    /**
     * Modules marked as unreadable, sorted.
     *
     * @return list<string>
     */
    public function unreadableModules(): array;
}
