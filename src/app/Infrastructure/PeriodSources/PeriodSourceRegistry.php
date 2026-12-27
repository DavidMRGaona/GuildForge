<?php

declare(strict_types=1);

namespace App\Infrastructure\PeriodSources;

use App\Application\PeriodSources\DTOs\PeriodSourceRegistrationDTO;
use App\Application\PeriodSources\Services\PeriodSourceRegistryInterface;

/** What the registry of every period contract does; each contract has a class of its own, so none sees the sources of another */
abstract class PeriodSourceRegistry implements PeriodSourceRegistryInterface
{
    /**
     * By class and owner: a class two owners register stays twice, so the reader refuses the one
     * whose type is not its owner's instead of the last one silently winning.
     *
     * @var array<string, PeriodSourceRegistrationDTO>
     */
    private array $sources = [];

    /** @var array<string, string> */
    private array $unreadable = [];

    public function register(string $class, ?string $module = null): void
    {
        $this->sources[$class.'|'.$module] = new PeriodSourceRegistrationDTO($class, $module);
        ksort($this->sources, SORT_STRING);
    }

    public function registerMany(array $classes, ?string $module = null): void
    {
        foreach ($classes as $class) {
            $this->register($class, $module);
        }
    }

    public function markUnreadable(string $module): void
    {
        $this->unreadable[$module] = $module;
        ksort($this->unreadable, SORT_STRING);
    }

    public function all(): array
    {
        return array_values($this->sources);
    }

    public function unreadableModules(): array
    {
        return array_values($this->unreadable);
    }
}
