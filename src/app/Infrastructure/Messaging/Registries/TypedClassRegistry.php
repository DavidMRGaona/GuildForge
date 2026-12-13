<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Registries;

use App\Domain\Messaging\ValueObjects\ParticipantRef;
use App\Domain\SiteBlocks\ValueObjects\SiteBlockKey;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Container\Container;
use Throwable;

/**
 * Keeps the classes modules register for one messaging contract and works out, once per process,
 * which type each one offers (core#905). It fails closed: a class that is not of the contract,
 * cannot be built, has an invalid type or one that is not its module's, or shares its type with
 * another class is left out with a warning once a day per class and reason. Warnings name class,
 * module, type and reason, and an exception only by its class. A singleton: it keeps class names,
 * never instances, so no request's state reaches another.
 */
abstract class TypedClassRegistry
{
    public const string WARNING_PREFIX = 'messaging:warned:';

    /** @var array<class-string, string> class => owning module */
    private array $classes = [];

    /** @var array<string, class-string>|null type => class */
    private ?array $resolved = null;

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

    /** The contract every class must implement. @return class-string */
    abstract protected function contract(): string;

    /** «context» or «party», for the warnings. */
    abstract protected function kind(): string;

    /** The type an instance of the contract offers. */
    abstract protected function typeOf(object $instance): string;

    /**
     * @param  class-string  $class
     */
    public function register(string $class, string $module): void
    {
        if (array_key_exists($class, $this->classes)) {
            if ($this->classes[$class] !== $module) {
                $this->warn($class, 'owner_conflict', 'A messaging class is already registered by another module; the second registration is ignored.', ['module' => $module, 'owner' => $this->classes[$class]]);
            }

            return;
        }

        $this->classes[$class] = $module;
        $this->resolved = null;
    }

    /**
     * @param  array<class-string>  $classes
     */
    public function registerMany(array $classes, string $module): void
    {
        foreach ($classes as $class) {
            $this->register($class, $module);
        }
    }

    /**
     * @return class-string|null
     */
    public function classFor(string $type): ?string
    {
        return $this->resolve()[$type] ?? null;
    }

    /**
     * @return list<string>
     */
    public function types(): array
    {
        return array_keys($this->resolve());
    }

    /**
     * @return array<string, class-string>
     */
    private function resolve(): array
    {
        if ($this->resolved !== null) {
            return $this->resolved;
        }

        /** @var array<string, list<class-string>> $byType */
        $byType = [];
        foreach ($this->classes as $class => $module) {
            $type = $this->typeFor($class, $module);
            if ($type !== null) {
                $byType[$type][] = $class;
            }
        }

        $resolved = [];
        foreach ($byType as $type => $classes) {
            // Two classes with one type: whichever won, the other's conversations would be read by it
            if (count($classes) > 1) {
                $this->warnings->warn('registry|'.$this->kind().'|'.$type.'|duplicate', 'Two messaging classes offer the same type; neither is used.', [
                    'kind' => $this->kind(),
                    'type' => $type,
                    'classes' => $classes,
                    'reason' => 'duplicate',
                ]);

                continue;
            }

            $resolved[$type] = $classes[0];
        }

        return $this->resolved = $resolved;
    }

    /**
     * @param  class-string  $class
     */
    private function typeFor(string $class, string $module): ?string
    {
        try {
            $instance = $this->container->make($class);
            if (! is_a($instance, $this->contract())) {
                return $this->warn($class, 'type', 'A registered messaging class does not implement its contract; it is left out.', ['module' => $module]);
            }

            $type = $this->typeOf($instance);
            $key = strlen($type) <= ParticipantRef::MAX_PARTY_TYPE_LENGTH ? SiteBlockKey::tryFrom($type) : null;
            if (! $key instanceof SiteBlockKey) {
                return $this->warn($class, 'key', 'A messaging class has an invalid type; it is left out.', ['module' => $module, 'type' => $type]);
            }

            if ($key->owner() !== $module) {
                return $this->warn($class, 'owner', 'A messaging type does not start with its module name; it is left out.', ['module' => $module, 'type' => $type]);
            }

            return $type;
        } catch (Throwable $exception) {
            // Only the class: a module's message may carry what a person can see
            return $this->warn($class, 'build', 'A messaging class could not be built; it is left out.', ['module' => $module, 'exception' => $exception::class]);
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function warn(string $class, string $reason, string $message, array $context): null
    {
        $this->warnings->warn('registry|'.$this->kind().'|'.$class.'|'.$reason, $message, [
            'kind' => $this->kind(),
            'class' => $class,
            ...$context,
            'reason' => $reason,
        ]);

        return null;
    }
}
