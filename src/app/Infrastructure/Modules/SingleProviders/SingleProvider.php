<?php

declare(strict_types=1);

namespace App\Infrastructure\Modules\SingleProviders;

use App\Application\Modules\Services\SingleProviderRegistryInterface;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Contracts\Container\Container;
use Throwable;

/**
 * Finds the one provider of a contract that one module at most may offer (core#1018), for the
 * reader of that contract. It builds the provider from the container on every call and fails
 * closed: no provider, two or more (none of them counts, so the answer never depends on the order
 * modules load), a class that cannot be built or one that does not implement the contract all
 * give null. Each of those but the first (a site without the module is no fault) is logged once a
 * day, with the contract, the provider class, its module and the reason, and an exception only by
 * its class.
 *
 * The reader calls the provider itself and reports what goes wrong there through warn(), so its
 * warnings keep the same shape. A new contract needs only its interface, its hook and its reader:
 *
 *     $provider = new SingleProvider(MyProviderInterface::class, $registry, $container, $warnings, 'My thing could not be read');
 *     $resolved = $provider->resolve();       // ResolvedSingleProvider<MyProviderInterface>|null
 *
 * @template T of object
 */
final readonly class SingleProvider
{
    /**
     * @param  class-string<T>  $contract
     * @param  string  $warningMessage  the log message of every warning about this contract
     */
    public function __construct(
        private string $contract,
        private SingleProviderRegistryInterface $registry,
        private Container $container,
        private DailyWarnings $warnings,
        private string $warningMessage,
    ) {}

    /**
     * Whether any module registered a provider, working or not. resolve() gives null both when
     * nobody offers the contract and when the provider is broken; a reader that must tell those
     * apart (a fallback only for a site without the module) asks this first.
     */
    public function isOffered(): bool
    {
        return $this->registry->registrationsOf($this->contract) !== [];
    }

    /**
     * @return ResolvedSingleProvider<T>|null
     */
    public function resolve(): ?ResolvedSingleProvider
    {
        $registrations = $this->registry->registrationsOf($this->contract);

        if ($registrations === []) {
            // Nobody offers it: a site without the module, not a fault
            return null;
        }

        if (count($registrations) > 1) {
            $this->warnings->warn(
                $this->contract.'|several_providers|'.implode(',', array_keys($registrations)),
                $this->warningMessage,
                [
                    'contract' => $this->contract,
                    'providers' => implode(', ', array_map(
                        static fn (string $module, string $class): string => $module.': '.$class,
                        array_keys($registrations),
                        $registrations,
                    )),
                    'reason' => 'several_providers',
                ],
            );

            return null;
        }

        $module = array_key_first($registrations);
        $class = $registrations[$module];

        try {
            $instance = $this->container->make($class);
        } catch (Throwable $exception) {
            $this->warnAbout($class, $module, 'unbuildable', $exception);

            return null;
        }

        if (! $instance instanceof $this->contract) {
            $this->warnAbout($class, $module, 'not_a_provider');

            return null;
        }

        return new ResolvedSingleProvider($instance, $class, $module);
    }

    /**
     * Warns, once a day, about something the provider did when the reader called it.
     *
     * @param  ResolvedSingleProvider<T>  $provider
     * @param  string  $reason  snake_case (`threw`, `broke_contract`)
     * @param  array<string, string|null>  $details  what else finds the fault (the rule broken, the id of
     *                                               the record), left out when null; each different one is
     *                                               warned on its own. Never anything a person entered
     */
    public function warn(ResolvedSingleProvider $provider, string $reason, ?Throwable $exception = null, array $details = []): void
    {
        $this->warnAbout($provider->class, $provider->module, $reason, $exception, $details);
    }

    /**
     * @param  array<string, string|null>  $details
     */
    private function warnAbout(string $class, string $module, string $reason, ?Throwable $exception = null, array $details = []): void
    {
        $this->warnings->warn(
            implode('|', [$this->contract, $class, $reason, ...array_values($details)]),
            $this->warningMessage,
            array_filter([
                'contract' => $this->contract,
                'provider' => $class,
                'module' => $module,
                'reason' => $reason,
                ...$details,
                // Its class only: a message may carry what a person entered
                'exception' => $exception instanceof Throwable ? $exception::class : null,
            ]),
        );
    }
}
