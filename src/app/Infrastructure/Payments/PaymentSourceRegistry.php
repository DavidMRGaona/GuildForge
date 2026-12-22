<?php

declare(strict_types=1);

namespace App\Infrastructure\Payments;

use App\Application\Payments\Contracts\PaymentSourceInterface;
use App\Application\Payments\DTOs\PaymentSourceRegistrationDTO;
use App\Application\Payments\Services\PaymentSourceRegistryInterface;
use App\Domain\Payments\ValueObjects\PaymentSourceType;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Container\Container;
use Throwable;

/**
 * Payment sources registered by the core and the modules (core#1024), each built the first time one
 * is asked for, only to check it and read its type. It keeps what it read and the class,
 * never the instance: it is a singleton, and an instance kept here would carry what it read in one
 * request or job into the next. It fails closed: a class that is not a source, has an invalid type
 * or one that is not its owner's is refused for good; a type another one also has is offered by
 * neither; a class that throws is refused only this time and built again on the next lookup, so a
 * passing failure in a long-running worker does not last until it restarts. Warnings (once a day per
 * class and reason) name the class, the module, the type and the reason, and an exception only by
 * its class.
 */
final class PaymentSourceRegistry implements PaymentSourceRegistryInterface
{
    /** Where the registry's, the reader's and the publisher's warnings are remembered for a day */
    public const string WARNING_PREFIX = 'payments:warned:';

    /** @var array<string, ?string> Class (or container id) => owning module (null for the core) */
    private array $classes = [];

    /** @var array<string, PaymentSourceRegistrationDTO|false> Class => what it read, or false when refused for good */
    private array $built = [];

    /** @var array<string, PaymentSourceRegistrationDTO>|null Type => registration, sorted by type; null until resolved */
    private ?array $offered = null;

    /** @var array<string, true> Types registered but not offered now, because two classes share them */
    private array $unavailable = [];

    /** Whether a class failed before its type could be read */
    private bool $unbuildable = false;

    /** @var array<string, PaymentSourceRegistrationDTO>|null What the latest lookup offered, cached or not */
    private ?array $latest = null;

    private readonly DailyWarnings $warnings;

    /**
     * @param  Cache|null  $cache  where warnings are remembered; the default store, asked for only when warning
     */
    public function __construct(
        private readonly Container $container,
        ?Cache $cache = null,
    ) {
        $this->warnings = new DailyWarnings(
            self::WARNING_PREFIX,
            fn (): Cache => $cache ?? $this->container->make(Cache::class),
        );
    }

    public function register(string $class, ?string $module = null): void
    {
        // A second owner of the same class would take over the first one's type
        if (array_key_exists($class, $this->classes)) {
            if ($this->classes[$class] !== $module) {
                $this->warnings->warn('registry|'.$class.'|owner_conflict', 'A payment source class is already registered by another owner; the second registration is ignored.', [
                    'class' => $class,
                    'module' => $module,
                    'owner' => $this->classes[$class],
                    'reason' => 'owner_conflict',
                ]);
            }

            return;
        }

        $this->classes[$class] = $module;
        $this->offered = $this->latest = null;
    }

    public function registerMany(array $classes, ?string $module = null): void
    {
        foreach ($classes as $class) {
            $this->register($class, $module);
        }
    }

    public function unregisterModule(string $module): void
    {
        $this->classes = array_filter(
            $this->classes,
            static fn (?string $owner): bool => $owner !== $module,
        );
        $this->built = array_intersect_key($this->built, $this->classes);
        $this->offered = $this->latest = null;
    }

    public function all(): array
    {
        return array_values($this->resolveAll());
    }

    public function find(string $type): ?PaymentSourceRegistrationDTO
    {
        return $this->resolveAll()[$type] ?? null;
    }

    public function isUnavailable(string $type): bool
    {
        // The latest lookup's answer: resolving again would build a failing class once more and
        // could contradict the find() just made
        $offered = $this->latest ?? $this->resolveAll();

        if (isset($offered[$type])) {
            return false;
        }

        return isset($this->unavailable[$type]) || $this->unbuildable;
    }

    /**
     * @return array<string, PaymentSourceRegistrationDTO>
     */
    private function resolveAll(): array
    {
        if ($this->offered !== null) {
            return $this->offered;
        }

        /** @var array<string, list<PaymentSourceRegistrationDTO>> $byType */
        $byType = [];
        $unbuildable = false;

        foreach ($this->classes as $class => $module) {
            $outcome = $this->built[$class] ?? $this->build($class, $module);

            if ($outcome instanceof PaymentSourceRegistrationDTO) {
                $this->built[$class] = $outcome;
                $byType[$outcome->type][] = $outcome;
            } elseif ($outcome === false) {
                $this->built[$class] = false;
            } else {
                $unbuildable = true;
            }
        }

        $offered = [];
        $unavailable = [];

        foreach ($byType as $type => $registrations) {
            // Whichever won, a consumer's payments of the other would be read from it
            if (count($registrations) > 1) {
                $this->warnings->warn('registry|'.$type.'|duplicate', 'Two payment sources have the same type; neither is offered.', [
                    'type' => $type,
                    'classes' => array_map(static fn (PaymentSourceRegistrationDTO $registration): string => $registration->class, $registrations),
                    'reason' => 'duplicate',
                ]);
                $unavailable[$type] = true;

                continue;
            }

            $offered[$type] = $registrations[0];
        }

        ksort($offered, SORT_STRING);
        $this->unavailable = $unavailable;
        $this->unbuildable = $unbuildable;

        // A passing failure is never remembered: the next lookup builds that class again
        if (! $unbuildable) {
            $this->offered = $offered;
        }

        return $this->latest = $offered;
    }

    /**
     * What an instance built only for this reads: its registration, false when it is refused for
     * good (not a source, an invalid or foreign type), or null when it throws, so it is tried again.
     */
    private function build(string $class, ?string $module): PaymentSourceRegistrationDTO|false|null
    {
        $context = ['class' => $class, 'module' => $module];

        try {
            $source = $this->container->make($class);

            if (! $source instanceof PaymentSourceInterface) {
                return $this->refuse($class, 'type', 'A registered payment source does not implement PaymentSourceInterface; it is left out.', $context);
            }

            $context['type'] = $source->type();
            $type = PaymentSourceType::tryFrom($source->type());

            if (! $type instanceof PaymentSourceType) {
                return $this->refuse($class, 'invalid_type', 'A payment source has an invalid type; it is left out.', $context);
            }

            // A module named `core`, or a type named after somebody else, would take over their records
            $owner = $module ?? PaymentSourceType::CORE_OWNER;
            if ($type->owner() !== $owner || $module === PaymentSourceType::CORE_OWNER) {
                return $this->refuse($class, 'owner', 'A payment source type does not start with its module name (core. for the core); it is left out.', $context);
            }
        } catch (Throwable $exception) {
            // Only the class: a module's message may carry what a person can see
            $this->warnings->warn('registry|'.$class.'|build', 'A payment source could not be built; it is tried again on the next lookup.', [
                ...$context,
                'reason' => 'build',
                'exception' => $exception::class,
            ]);

            return null;
        }

        return new PaymentSourceRegistrationDTO($type->value, $module, $class);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function refuse(string $class, string $reason, string $message, array $context): false
    {
        $this->warnings->warn('registry|'.$class.'|'.$reason, $message, [...$context, 'reason' => $reason]);

        return false;
    }
}
