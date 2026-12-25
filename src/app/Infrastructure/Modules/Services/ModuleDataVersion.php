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
     * The version installed, unless it cannot run on this site: it is neither loaded nor migrated now, so the
     * data is that of the last one that ran, which is the installed one itself when it was the core that changed
     * under it (core#1319). When nobody knows which one ran, or its files are missing or cannot be read, the
     * installed one, so nothing kept of an earlier one passes for it.
     *
     * @param  string|null  $ran  the last version that could run, as KeptPolicyPiecesDTO::$ranVersion says
     */
    public function of(Module $module, ?string $ran): string
    {
        $installed = $module->version()->value();
        $reasons = array_map(static fn (CompatibilityIssue $issue): string => $issue->reasonKey, $this->compatibility->checkInstalled($module->name())->issues);
        $cannotRun = $reasons !== [] && array_intersect($reasons, [CompatibilityIssue::MANIFEST_MISSING, CompatibilityIssue::MANIFEST_INVALID]) === [];

        return $cannotRun ? $ran ?? $installed : $installed;
    }
}
