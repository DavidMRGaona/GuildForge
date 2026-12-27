<?php

declare(strict_types=1);

namespace App\Application\SiteNotifications\Services;

use App\Application\SiteNotifications\DTOs\NamedPeopleSourceRegistrationDTO;

/**
 * The classes modules registered to say which of the people they name are still somebody (core#1216),
 * never instances: each one is built and checked when it is asked, so none carries one request's state
 * into another and one that fails to build is built again the next time.
 */
interface NamedPeopleSourceRegistryInterface
{
    /**
     * @param  array<string>  $classes  classes or container ids of NamedPeopleSourceInterface
     */
    public function registerMany(array $classes, string $module): void;

    /** The module's hook threw: it may offer sources, and nobody can tell which */
    public function markUnreadable(string $module): void;

    public function isUnreadable(string $module): bool;

    /**
     * What a module registered, sorted by class.
     *
     * @return list<NamedPeopleSourceRegistrationDTO>
     */
    public function ofOwner(string $module): array;

    /**
     * The modules that registered something, unreadable ones included, sorted.
     *
     * @return list<string>
     */
    public function owners(): array;
}
