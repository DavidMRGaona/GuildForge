<?php

declare(strict_types=1);

namespace App\Application\Mail\Services;

use App\Application\Mail\DTOs\MailSubjectTitleSourceRegistrationDTO;

/**
 * The classes modules registered to name what they tell people about (core#1229), never instances:
 * each one is built and checked when it is asked, so none carries one request's state into another
 * and one that fails to build is built again the next time.
 */
interface MailSubjectTitleSourceRegistryInterface
{
    /**
     * @param  string  $class  class or container id of a MailSubjectTitleSourceInterface
     */
    public function register(string $class, string $module): void;

    /**
     * @param  array<string>  $classes
     */
    public function registerMany(array $classes, string $module): void;

    /** The module's hook threw: it may offer sources, and nobody can tell which */
    public function markUnreadable(string $module): void;

    public function isUnreadable(string $module): bool;

    /**
     * What a module registered, sorted by class.
     *
     * @return list<MailSubjectTitleSourceRegistrationDTO>
     */
    public function ofOwner(string $module): array;
}
