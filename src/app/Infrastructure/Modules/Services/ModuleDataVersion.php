<?php

declare(strict_types=1);

namespace App\Infrastructure\Modules\Services;

use App\Application\Modules\Services\ModuleCompatibilityServiceInterface;
use App\Domain\Modules\Entities\Module;
use App\Domain\Modules\ValueObjects\CompatibilityIssue;

/**
 * Which version of an installed module its data is of (core#1288).
 */
final readonly class ModuleDataVersion
{
    public function __construct(
        private ModuleCompatibilityServiceInterface $compatibility,
    ) {}

    /**
     * The version installed, whatever it did, or an earlier one when the one installed cannot run on this site:
     * it is neither loaded nor migrated, so what is there is what the earlier one left. A module whose files are
     * missing or cannot be read did run, so it is no such case.
     */
    public function isOf(Module $module, string $version): bool
    {
        if ($module->version()->value() === $version) {
            return true;
        }

        $reasons = array_map(static fn (CompatibilityIssue $issue): string => $issue->reasonKey, $this->compatibility->checkInstalled($module->name())->issues);

        return $reasons !== [] && array_intersect($reasons, [CompatibilityIssue::MANIFEST_MISSING, CompatibilityIssue::MANIFEST_INVALID]) === [];
    }
}
