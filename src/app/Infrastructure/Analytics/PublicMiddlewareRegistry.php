<?php

declare(strict_types=1);

namespace App\Infrastructure\Analytics;

use App\Application\Analytics\Services\PublicMiddlewareRegistryInterface;
use App\Infrastructure\Support\DailyWarnings;
use Throwable;

/**
 * The middleware modules declare as public (core#998). Declarations are checked when first asked
 * for: a value that is not a class, a class that does not exist or one outside the declaring
 * module's namespace is left out and warned once a day, with the module and the reason. A module's
 * namespace must itself be inside `Modules\`, so the core's and vendors' classes can never be
 * declared. The rule stays closed for everything else: only what a loaded module declares of its own counts.
 */
final class PublicMiddlewareRegistry implements PublicMiddlewareRegistryInterface
{
    public const string MODULE_NAMESPACE_ROOT = 'Modules\\';

    public const string WARNING_PREFIX = 'analytics:middleware:warned:';

    /** @var list<array{classes: list<mixed>, module: string, namespace: string}> */
    private array $registered = [];

    /** @var list<class-string>|null */
    private ?array $resolved = null;

    /**
     * @param  string  $namespaceRoot  where every module's namespace must live; a manifest naming the
     *                                 core's or a vendor's (`App\Http\Middleware`, `Illuminate`) is refused
     */
    public function __construct(
        private readonly DailyWarnings $warnings,
        private readonly string $namespaceRoot = self::MODULE_NAMESPACE_ROOT,
    ) {}

    public function registerMany(array $classes, string $module, string $namespace): void
    {
        $this->registered[] = ['classes' => $classes, 'module' => $module, 'namespace' => $namespace];
        $this->resolved = null;
    }

    public function unreadable(string $module, string $exception): void
    {
        $this->warnings->warn(
            'unreadable:'.$module,
            'A module\'s public middleware could not be read; it declares none.',
            ['module' => $module, 'exception' => $exception],
        );
    }

    public function classes(): array
    {
        if ($this->resolved !== null) {
            return $this->resolved;
        }

        $kept = [];

        foreach ($this->registered as $entry) {
            foreach ($entry['classes'] as $class) {
                $valid = $this->valid($class, $entry['module'], $entry['namespace']);
                if ($valid !== null) {
                    $kept[$valid] = true;
                }
            }
        }

        $classes = array_keys($kept);
        sort($classes);

        return $this->resolved = $classes;
    }

    /**
     * @return class-string|null
     */
    private function valid(mixed $class, string $module, string $namespace): ?string
    {
        if (! is_string($class)) {
            $this->refuse($module, 'not_a_class', '');

            return null;
        }

        $class = ltrim($class, '\\');
        $prefix = trim($namespace, '\\').'\\';

        if (! str_starts_with($prefix, $this->namespaceRoot) || $prefix === $this->namespaceRoot) {
            $this->refuse($module, 'namespace', $namespace);

            return null;
        }

        if (! str_starts_with($class, $prefix)) {
            $this->refuse($module, 'foreign', $class);

            return null;
        }

        try {
            if (! class_exists($class)) {
                $this->refuse($module, 'unknown', $class);

                return null;
            }
        } catch (Throwable) {
            $this->refuse($module, 'unknown', $class);

            return null;
        }

        return $class;
    }

    private function refuse(string $module, string $reason, string $class): void
    {
        $this->warnings->warn(
            'refused:'.$module.':'.$reason.':'.$class,
            'A module declared a public middleware that is not usable; it is ignored.',
            ['module' => $module, 'reason' => $reason, 'class' => $class],
        );
    }
}
