<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\PersonalData\DTOs\PersonalDataSourceRegistrationDTO;
use App\Application\PersonalData\DTOs\PersonalDataSourceSetDTO;
use App\Application\PersonalData\Services\PersonalDataSourceRegistryInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSourceKey;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Container\Container;
use Throwable;

/**
 * Personal data sources registered by the core and the modules (core#1055), each built the first
 * time one is asked for, only to check it and read its key. It keeps what it read and the class,
 * never the instance: it is a singleton, and an instance kept here would carry one request's state
 * into the next. A class that is not a source, has an invalid key or one that is not its owner's is
 * refused for good; a key another one also has is offered by neither; a class that throws is refused
 * only this time and built again on the next lookup. Whatever is left out is listed by unavailable(),
 * so the reader can fail closed. Warnings (once a day per class and reason) name the class, the
 * module, the key and the reason, and an exception only by its class.
 */
final class PersonalDataSourceRegistry implements PersonalDataSourceRegistryInterface
{
    /** Where the registry's and the reader's warnings are remembered for a day */
    public const string WARNING_PREFIX = 'personal_data:warned:';

    /** @var array<string, ?string> Class (or container id) => owning module (null for the core) */
    private array $classes = [];

    /** @var array<string, true> Modules whose word cannot be trusted: a hook threw, or it contradicts itself */
    private array $unreadable = [];

    /** @var array<string, true> Modules without sources that do not say they keep nothing */
    private array $undeclared = [];

    /** @var array<string, PersonalDataSourceRegistrationDTO|false> Class => what it read, or false when refused for good */
    private array $built = [];

    /** @var array<string, PersonalDataSourceRegistrationDTO>|null Key => registration, sorted by key; null until resolved */
    private ?array $offered = null;

    /** @var list<string> What the cached lookup left out (only cached when complete: always empty then) */
    private array $unavailable = [];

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
        // A second owner of the same class would take over the first one's key
        if (array_key_exists($class, $this->classes)) {
            if ($this->classes[$class] !== $module) {
                $this->warnings->warn('registry|'.$class.'|owner_conflict', 'A personal data source class is already registered by another owner; the second owner counts as a broken source.', [
                    'class' => $class,
                    'module' => $module,
                    'owner' => $this->classes[$class],
                    'reason' => 'owner_conflict',
                ]);

                // Its data would be in no answer, and it is not a module without sources
                if ($module !== null) {
                    $this->unreadable[$module] = true;
                    $this->offered = null;
                }
            }

            return;
        }

        $this->classes[$class] = $module;
        $this->offered = null;
    }

    public function registerMany(array $classes, ?string $module = null): void
    {
        foreach ($classes as $class) {
            $this->register($class, $module);
        }
    }

    public function markUnreadable(string $module, string $reason = 'hook'): void
    {
        $this->unreadable[$module] = true;
        $this->offered = null;
        $this->warnings->warn('registry|'.$module.'|'.$reason, 'A module could not say what personal data it keeps, or contradicts itself; every export and erasure fails until it is fixed.', [
            'module' => $module,
            'reason' => $reason,
        ]);
    }

    public function markUndeclared(string $module): void
    {
        $this->undeclared[$module] = true;
    }

    public function undeclaredModules(): array
    {
        $names = array_map(strval(...), array_keys($this->undeclared));
        sort($names, SORT_STRING);

        return $names;
    }

    public function unregisterModule(string $module): void
    {
        unset($this->unreadable[$module], $this->undeclared[$module]);
        $this->classes = array_filter(
            $this->classes,
            static fn (?string $owner): bool => $owner !== $module,
        );
        $this->built = array_intersect_key($this->built, $this->classes);
        $this->offered = null;
    }

    public function resolve(): PersonalDataSourceSetDTO
    {
        [$offered, $unavailable] = $this->lookup();

        return new PersonalDataSourceSetDTO(array_values($offered), $unavailable);
    }

    public function all(): array
    {
        return array_values($this->lookup()[0]);
    }

    public function find(string $key): ?PersonalDataSourceRegistrationDTO
    {
        return $this->lookup()[0][$key] ?? null;
    }

    public function unavailable(): array
    {
        return $this->lookup()[1];
    }

    /**
     * What is offered and what is not, from one and the same lookup.
     *
     * @return array{0: array<string, PersonalDataSourceRegistrationDTO>, 1: list<string>}
     */
    private function lookup(): array
    {
        if ($this->offered !== null) {
            return [$this->offered, $this->unavailable];
        }

        /** @var array<string, list<PersonalDataSourceRegistrationDTO>> $byKey */
        $byKey = [];
        /** @var array<string, true> $unavailable */
        $unavailable = $this->unreadable;
        $passing = false;

        foreach ($this->classes as $class => $module) {
            $outcome = $this->built[$class] ?? $this->build($class, $module);

            if ($outcome instanceof PersonalDataSourceRegistrationDTO) {
                $this->built[$class] = $outcome;
                $byKey[$outcome->key][] = $outcome;
            } elseif ($outcome === false) {
                $this->built[$class] = false;
                $unavailable[$class] = true;
            } else {
                // It threw before its key could be read: named by its class
                $unavailable[$class] = true;
                $passing = true;
            }
        }

        $offered = [];

        foreach ($byKey as $key => $registrations) {
            if (count($registrations) > 1) {
                $this->warnings->warn('registry|'.$key.'|duplicate', 'Two personal data sources have the same key; neither is offered.', [
                    'key' => $key,
                    'classes' => array_map(static fn (PersonalDataSourceRegistrationDTO $registration): string => $registration->class, $registrations),
                    'reason' => 'duplicate',
                ]);
                $unavailable[$key] = true;

                continue;
            }

            $offered[$key] = $registrations[0];
        }

        ksort($offered, SORT_STRING);
        $names = array_map(strval(...), array_keys($unavailable));
        sort($names, SORT_STRING);

        // A passing failure is never remembered: the next lookup builds that class again
        if (! $passing) {
            $this->offered = $offered;
            $this->unavailable = $names;
        }

        return [$offered, $names];
    }

    /**
     * What an instance built only for this reads: its registration, false when it is refused for
     * good (not a source, an invalid or foreign key), or null when it throws, so the failure is
     * retried.
     */
    private function build(string $class, ?string $module): PersonalDataSourceRegistrationDTO|false|null
    {
        $context = ['class' => $class, 'module' => $module];

        try {
            $source = $this->container->make($class);

            if (! $source instanceof PersonalDataSourceInterface) {
                return $this->refuse($class, 'type', 'A registered personal data source does not implement PersonalDataSourceInterface; it is left out.', $context);
            }

            $context['key'] = $readKey = $source->key();
            $key = PersonalDataSourceKey::tryFrom($readKey);

            if (! $key instanceof PersonalDataSourceKey) {
                return $this->refuse($class, 'invalid_key', 'A personal data source has an invalid key; it is left out.', $context);
            }

            // A module named `core`, or a key named after somebody else, would take over their files
            $owner = $module ?? PersonalDataSourceKey::CORE_OWNER;
            if ($key->owner() !== $owner || $module === PersonalDataSourceKey::CORE_OWNER) {
                return $this->refuse($class, 'owner', 'A personal data source key does not start with its module name (core. for the core); it is left out.', $context);
            }
        } catch (Throwable $exception) {
            // Only the class: a module's message may carry somebody's data
            $this->warnings->warn('registry|'.$class.'|build', 'A personal data source could not be built; it is tried again on the next lookup.', [
                ...$context,
                'reason' => 'build',
                'exception' => $exception::class,
            ]);

            return null;
        }

        return new PersonalDataSourceRegistrationDTO($key->value, $module, $class);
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
