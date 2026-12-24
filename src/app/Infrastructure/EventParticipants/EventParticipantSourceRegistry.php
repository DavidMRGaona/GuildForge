<?php

declare(strict_types=1);

namespace App\Infrastructure\EventParticipants;

use App\Application\EventParticipants\Contracts\EventParticipantSourceInterface;
use App\Application\EventParticipants\Services\EventParticipantSourceRegistryInterface;

final class EventParticipantSourceRegistry implements EventParticipantSourceRegistryInterface
{
    /** @var array<class-string<EventParticipantSourceInterface>, ?string> Source class to its module, null for the core. */
    private array $sources = [];

    /** @var array<string, true> */
    private array $withoutSources = [];

    /** @var array<string, string> */
    private array $unreadable = [];

    public function register(string $sourceClass, ?string $module = null): void
    {
        $this->sources[$sourceClass] = $module;
        ksort($this->sources);

        if ($module !== null) {
            unset($this->withoutSources[$module]);
        }
    }

    public function registerMany(array $sourceClasses, ?string $module = null): void
    {
        foreach ($sourceClasses as $sourceClass) {
            $this->register($sourceClass, $module);
        }
    }

    public function all(): array
    {
        return $this->sources;
    }

    public function markWithoutSources(string $module): void
    {
        $this->withoutSources[$module] = true;
    }

    public function isWithoutSources(string $module): bool
    {
        return isset($this->withoutSources[$module]);
    }

    public function markUnreadable(string $module): void
    {
        $this->unreadable[$module] = $module;
        ksort($this->unreadable, SORT_STRING);
    }

    public function unreadableModules(): array
    {
        return array_values($this->unreadable);
    }

    public function unregisterModule(string $module): void
    {
        unset($this->withoutSources[$module], $this->unreadable[$module]);
        $this->sources = array_filter(
            $this->sources,
            static fn (?string $sourceModule): bool => $sourceModule !== $module,
        );
    }

    public function clear(): void
    {
        $this->sources = [];
        $this->withoutSources = [];
        $this->unreadable = [];
    }
}
