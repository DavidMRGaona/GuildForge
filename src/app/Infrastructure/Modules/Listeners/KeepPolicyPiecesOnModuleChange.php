<?php

declare(strict_types=1);

namespace App\Infrastructure\Modules\Listeners;

use App\Application\Legal\Services\PolicyPiecesKeepRunnerInterface;
use App\Domain\Modules\Events\ModuleEnabled;
use App\Domain\Modules\Events\ModuleUpdated;
use App\Domain\Updates\Events\ModuleUpdateCompleted;

/**
 * Keeps what a module that was just enabled or updated says in the privacy policy (core#1288). Never on
 * ModuleInstalled: a module on the site but never turned on has no data, so nothing is said of it. Nor inside
 * module:finish-update, whose failure would put the old files back over a database already changed.
 */
final readonly class KeepPolicyPiecesOnModuleChange
{
    public function __construct(
        private PolicyPiecesKeepRunnerInterface $runner,
    ) {}

    public function handle(ModuleEnabled|ModuleUpdated|ModuleUpdateCompleted $event): void
    {
        $this->runner->keep($event->moduleName);
    }
}
