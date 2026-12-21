<?php

declare(strict_types=1);

namespace App\Infrastructure\Modules\SingleProviders;

use App\Application\Modules\Services\SingleProviderRegistryInterface;

final class SingleProviderRegistry implements SingleProviderRegistryInterface
{
    /** @var array<class-string, array<string, string>> Contract to its provider classes by module. */
    private array $providers = [];

    public function register(string $contract, string $providerClass, string $module): void
    {
        $this->providers[$contract][$module] = $providerClass;
        ksort($this->providers[$contract]);
    }

    public function registrationsOf(string $contract): array
    {
        return $this->providers[$contract] ?? [];
    }

    public function forget(string $contract): void
    {
        unset($this->providers[$contract]);
    }

    public function unregisterModule(string $module): void
    {
        foreach (array_keys($this->providers) as $contract) {
            unset($this->providers[$contract][$module]);

            if ($this->providers[$contract] === []) {
                unset($this->providers[$contract]);
            }
        }
    }

    public function clear(): void
    {
        $this->providers = [];
    }
}
