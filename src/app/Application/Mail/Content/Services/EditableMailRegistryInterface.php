<?php

declare(strict_types=1);

namespace App\Application\Mail\Content\Services;

use App\Application\Mail\Content\Contracts\EditableMailInterface;
use App\Application\Mail\Content\DTOs\EditableMailRegistrationDTO;

/**
 * The editable mails of the core and the enabled modules (core#1005). Keeps classes, never
 * instances; leaves out, with a warning once a day, whatever cannot be offered.
 */
interface EditableMailRegistryInterface
{
    /**
     * @param  string  $class  a class (or container id) implementing EditableMailInterface
     * @param  string|null  $module  the owning module, null for the core
     */
    public function register(string $class, ?string $module = null): void;

    /**
     * @param  array<string>  $classes
     */
    public function registerMany(array $classes, ?string $module = null): void;

    public function unregisterModule(string $module): void;

    /**
     * The core's mails first, then the modules', each group by key.
     *
     * @return list<EditableMailRegistrationDTO>
     */
    public function all(): array;

    public function find(string $key): ?EditableMailRegistrationDTO;

    /** A new instance of the mail with that key; null (with a warning) when unknown or it cannot be built */
    public function build(string $key): ?EditableMailInterface;
}
