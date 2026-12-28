<?php

declare(strict_types=1);

namespace App\Infrastructure\Modules\Services;

use App\Domain\Modules\Exceptions\ModuleMigrationViolationException;
use App\Domain\Modules\ValueObjects\CoreTableRegistry;
use Closure;

final class ModuleSchemaGuard
{
    private bool $active = false;

    private string $currentModuleName = '';

    /** @var array<int, string> */
    private array $allowedPrefixes = [];

    public function __construct(
        private readonly CoreTableRegistry $registry,
    ) {}

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function protect(string $moduleName, Closure $callback): mixed
    {
        $this->active = true;
        $this->currentModuleName = $moduleName;
        $this->allowedPrefixes = self::derivePrefixes($moduleName);

        try {
            return $callback();
        } finally {
            $this->active = false;
            $this->currentModuleName = '';
            $this->allowedPrefixes = [];
        }
    }

    public function assertPermitted(string $operation, string $tableName): void
    {
        if (! $this->active) {
            return;
        }

        if ($this->registry->isCore($tableName)) {
            throw ModuleMigrationViolationException::withViolations(
                $this->currentModuleName,
                'runtime',
                ["{$operation} on core table '{$tableName}' is not permitted"],
            );
        }

        if (! $this->hasAllowedPrefix($tableName)) {
            throw ModuleMigrationViolationException::withViolations(
                $this->currentModuleName,
                'runtime',
                ["{$operation} on table '{$tableName}' is not permitted (not owned by module '{$this->currentModuleName}')"],
            );
        }
    }

    /**
     * Whether a table is the module's, going by its name. One that also fits a longer prefix of another
     * module is that one's: `forum_bridge_links` is of `forum-bridge`, not of `forum`.
     *
     * @param  list<string>  $otherModules  The names of the modules known
     */
    public function owns(string $moduleName, string $tableName, array $otherModules = []): bool
    {
        $length = self::prefixLength($moduleName, $tableName);

        return $length > 0
            && ! $this->registry->isCore($tableName)
            && ! array_any($otherModules, static fn (string $other): bool => self::prefixLength($other, $tableName) > $length);
    }

    /** Of the longest prefix of the module the table starts with, 0 for none */
    private static function prefixLength(string $moduleName, string $tableName): int
    {
        return max(0, ...array_map(
            static fn (string $prefix): int => str_starts_with($tableName, $prefix) ? strlen($prefix) : 0,
            self::derivePrefixes($moduleName),
        ));
    }

    private function hasAllowedPrefix(string $tableName): bool
    {
        return array_any($this->allowedPrefixes, fn ($prefix) => str_starts_with($tableName, $prefix));
    }

    /**
     * @return array<int, string>
     */
    public static function derivePrefixes(string $moduleName): array
    {
        $withoutHyphens = str_replace('-', '', $moduleName);
        $withUnderscores = str_replace('-', '_', $moduleName);

        $prefixes = [$withoutHyphens.'_'];

        if ($withUnderscores !== $withoutHyphens) {
            $prefixes[] = $withUnderscores.'_';
        }

        return $prefixes;
    }
}
