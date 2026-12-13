<?php

declare(strict_types=1);

namespace App\Application\Messaging\Services;

/**
 * The conversation context classes the enabled modules register (core#905). Classes, never
 * instances: a class that is not a ConversationContextInterface, cannot be built, has an invalid type
 * or one that is not its module's, or shares its type with another class is left out with a daily
 * warning, never an exception.
 */
interface ConversationContextRegistryInterface
{
    /**
     * @param  class-string  $class
     * @param  string  $module  the module that owns it
     */
    public function register(string $class, string $module): void;

    /**
     * @param  array<class-string>  $classes
     */
    public function registerMany(array $classes, string $module): void;

    /**
     * The class registered for the type, or null when nobody offers it now.
     *
     * @return class-string|null
     */
    public function classFor(string $type): ?string;

    /**
     * @return list<string> every type offered now
     */
    public function types(): array;
}
