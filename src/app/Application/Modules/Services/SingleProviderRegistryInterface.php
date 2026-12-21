<?php

declare(strict_types=1);

namespace App\Application\Modules\Services;

/**
 * Contracts that one module at most may offer (core#1018): the fee schedule, and any other whose
 * answer must come from a single source of truth. It keeps, per contract, the class each module
 * registered, never instances; whoever reads a contract builds its provider when asked
 * (App\Infrastructure\Modules\SingleProviders\SingleProvider), so no provider carries one
 * request's state into another.
 *
 * It never decides: two modules registering the same contract are both kept here, and the reader
 * then treats the contract as offered by nobody.
 */
interface SingleProviderRegistryInterface
{
    /**
     * Registering the same contract again from the same module replaces its class.
     *
     * @param  class-string  $contract  the interface the provider implements
     * @param  string  $providerClass  checked only when the provider is built
     */
    public function register(string $contract, string $providerClass, string $module): void;

    /**
     * The classes registered for a contract by module, sorted by module.
     *
     * @param  class-string  $contract
     * @return array<string, string>
     */
    public function registrationsOf(string $contract): array;

    /**
     * Forgets every provider of one contract (tests standing for the module that offers it).
     *
     * @param  class-string  $contract
     */
    public function forget(string $contract): void;

    public function unregisterModule(string $module): void;

    public function clear(): void;
}
