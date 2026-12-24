<?php

declare(strict_types=1);

namespace App\Infrastructure\Mail\Preferences;

use App\Application\Mail\DTOs\MailSubjectTitleSourceRegistrationDTO;
use App\Application\Mail\Services\MailSubjectTitleSourceRegistryInterface;

final class MailSubjectTitleSourceRegistry implements MailSubjectTitleSourceRegistryInterface
{
    /** @var array<string, array<string, MailSubjectTitleSourceRegistrationDTO>> by module and class */
    private array $sources = [];

    /** @var array<string, true> */
    private array $unreadable = [];

    public function register(string $class, string $module): void
    {
        $this->sources[$module][$class] = new MailSubjectTitleSourceRegistrationDTO($class, $module);
        ksort($this->sources[$module], SORT_STRING);
    }

    public function registerMany(array $classes, string $module): void
    {
        foreach ($classes as $class) {
            $this->register($class, $module);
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
}
