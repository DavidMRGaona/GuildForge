<?php

declare(strict_types=1);

namespace App\Infrastructure\EventParticipants;

use App\Application\EventParticipants\Contracts\EventParticipantSourceInterface;
use App\Application\EventParticipants\Services\EventParticipantSourceRegistryInterface;

final class EventParticipantSourceRegistry implements EventParticipantSourceRegistryInterface
{
    /** @var array<class-string<EventParticipantSourceInterface>, ?string> Source class to its module, null for the core. */
    private array $sources = [];

    public function register(string $sourceClass, ?string $module = null): void
    {
        $this->sources[$sourceClass] = $module;
        ksort($this->sources);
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

    public function unregisterModule(string $module): void
    {
        $this->sources = array_filter(
            $this->sources,
            static fn (?string $sourceModule): bool => $sourceModule !== $module,
        );
    }

    public function clear(): void
    {
        $this->sources = [];
    }
}
