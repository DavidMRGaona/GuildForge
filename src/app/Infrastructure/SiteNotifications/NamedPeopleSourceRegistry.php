<?php

declare(strict_types=1);

namespace App\Infrastructure\SiteNotifications;

use App\Application\SiteNotifications\DTOs\NamedPeopleSourceRegistrationDTO;
use App\Application\SiteNotifications\Services\NamedPeopleSourceRegistryInterface;

final class NamedPeopleSourceRegistry implements NamedPeopleSourceRegistryInterface
{
    /** @var array<string, array<string, NamedPeopleSourceRegistrationDTO>> by module and class */
    private array $sources = [];

    /** @var array<string, true> */
    private array $unreadable = [];

    public function registerMany(array $classes, string $module): void
    {
        foreach ($classes as $class) {
            $this->sources[$module][$class] = new NamedPeopleSourceRegistrationDTO($class, $module);
            ksort($this->sources[$module], SORT_STRING);
        }
    }

    public function markUnreadable(string $module): void
    {
        $this->unreadable[$module] = true;
    }

    public function isUnreadable(string $module): bool
    {
        return isset($this->unreadable[$module]);
    }

    public function ofOwner(string $module): array
    {
        return array_values($this->sources[$module] ?? []);
    }

    public function owners(): array
    {
        $owners = array_map(strval(...), array_keys($this->sources + $this->unreadable));
        sort($owners, SORT_STRING);

        return $owners;
    }
}
