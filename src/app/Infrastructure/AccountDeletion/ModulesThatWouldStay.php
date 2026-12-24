<?php

declare(strict_types=1);

namespace App\Infrastructure\AccountDeletion;

use App\Application\AccountDeletion\DTOs\ModulesLeftOutDTO;
use App\Application\Modules\Services\InactiveModulesInterface;
use App\Application\PersonalData\Services\PersonalDataSourceRegistryInterface;

/** The modules an erasure would not cover now, to tell of them while there is still time (core#1057) */
final readonly class ModulesThatWouldStay
{
    public function __construct(
        private InactiveModulesInterface $inactiveModules,
        private PersonalDataSourceRegistryInterface $sources,
    ) {}

    /** Throws while the installed modules cannot be read: the erasure itself fails then, and says so */
    public function now(): ModulesLeftOutDTO
    {
        $notRunning = $this->inactiveModules->read();
        // As the reader names them: one turned off while still loaded is inactive, not undeclared
        $undeclared = array_values(array_diff($this->sources->undeclaredModules(), $notRunning->inactive));

        return ModulesLeftOutDTO::tellingApart($notRunning->inactive, $undeclared, $notRunning->uninstalled);
    }
}
