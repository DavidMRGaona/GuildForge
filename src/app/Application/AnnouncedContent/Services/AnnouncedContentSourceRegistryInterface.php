<?php

declare(strict_types=1);

namespace App\Application\AnnouncedContent\Services;

use App\Application\AnnouncedContent\DTOs\AnnouncedContentSourceRegistrationDTO;

/**
 * The announced content source classes the core and the modules registered (core#1169), never
 * instances: the reader builds and checks each one when it is asked, so no source carries one job's
 * state into another and a passing failure does not last until a worker restarts.
 */
interface AnnouncedContentSourceRegistryInterface
{
    /**
     * @param  string  $class  class or container id of an AnnouncedContentSourceInterface
     * @param  string|null  $module  owner; null for the core
     */
    public function register(string $class, ?string $module = null): void;

    /**
     * @param  array<string>  $classes
     */
    public function registerMany(array $classes, ?string $module = null): void;

    /** The module's hook threw: it may offer sources, and nobody can tell which */
    public function markUnreadable(string $module): void;

    public function isUnreadable(string $module): bool;

    /**
     * What an owner registered, sorted by class.
     *
     * @return list<AnnouncedContentSourceRegistrationDTO>
     */
    public function ofOwner(string $owner): array;
}
