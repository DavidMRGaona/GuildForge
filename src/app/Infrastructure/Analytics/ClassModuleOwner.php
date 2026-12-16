<?php

declare(strict_types=1);

namespace App\Infrastructure\Analytics;

use App\Application\Modules\Services\EnabledModulesResolverInterface;
use App\Domain\Modules\Entities\Module;

/**
 * The module a class belongs to, for usage analytics (core#942, core#943): the enabled module
 * whose namespace holds it, `core` otherwise.
 */
final readonly class ClassModuleOwner
{
    public const string CORE = 'core';

    public function __construct(
        private EnabledModulesResolverInterface $modules,
    ) {}

    public function moduleOf(string $class): string
    {
        $class = ltrim($class, '\\');

        foreach ($this->modules->modules() as $module) {
            /** @var Module $module */
            $namespace = trim($module->namespace(), '\\').'\\';
            if ($namespace !== '\\' && str_starts_with($class, $namespace)) {
                return $module->name()->value;
            }
        }

        return self::CORE;
    }
}
