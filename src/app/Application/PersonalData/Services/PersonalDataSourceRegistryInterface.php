<?php

declare(strict_types=1);

namespace App\Application\PersonalData\Services;

use App\Application\PersonalData\DTOs\PersonalDataSourceRegistrationDTO;
use App\Application\PersonalData\DTOs\PersonalDataSourceSetDTO;

/**
 * The personal data sources the core and the enabled modules offer (core#1055). A singleton filled
 * while the modules boot; it keeps classes, never instances. A class that is not a
 * PersonalDataSourceInterface, has an invalid key or one that does not start with its owner is left
 * out for good; two with one key are both left out; a class that throws while it is built is left out
 * until it builds again (tried again on the next lookup). Each is warned once a day per class and
 * reason (`personal_data:warned:`). What is left out is still listed by unavailable(), so readers
 * fail closed instead of answering without it.
 */
interface PersonalDataSourceRegistryInterface
{
    /**
     * A class another owner registered already is refused, and the module is listed as unavailable.
     *
     * @param  string  $class  class or container id of a PersonalDataSourceInterface
     * @param  string|null  $module  owner; null for the core
     */
    public function register(string $class, ?string $module = null): void;

    /**
     * @param  array<string>  $classes
     */
    public function registerMany(array $classes, ?string $module = null): void;

    /**
     * What the module says about its personal data cannot be trusted: a hook threw (`hook`), or it
     * offers sources and says it keeps nothing (`contradiction`). It is listed by name as
     * unavailable, never taken for a module without personal data.
     */
    public function markUnreadable(string $module, string $reason = 'hook'): void;

    /** The module runs, offers no source and does not say it keeps nothing about people (core#1083) */
    public function markUndeclared(string $module): void;

    /**
     * Running modules that may keep personal data nobody can hand over or erase (core#1083).
     *
     * @return list<string> module names, sorted
     */
    public function undeclaredModules(): array;

    public function unregisterModule(string $module): void;

    /**
     * One lookup: the sources offered now and what is registered but cannot be offered. What reads
     * every source uses this, never all() and unavailable() apart.
     */
    public function resolve(): PersonalDataSourceSetDTO;

    /**
     * The sources offered now, sorted by key.
     *
     * @return list<PersonalDataSourceRegistrationDTO>
     */
    public function all(): array;

    public function find(string $key): ?PersonalDataSourceRegistrationDTO;

    /**
     * What is registered but not offered, in a lookup of its own: the keys of duplicated sources and
     * the classes of the rest (refused, or failing to build), and modules marked unreadable. Sorted; empty when every registered
     * class is offered.
     *
     * @return list<string>
     */
    public function unavailable(): array;
}
