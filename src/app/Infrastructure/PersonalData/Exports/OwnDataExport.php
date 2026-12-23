<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Exports;

use App\Application\Modules\Services\InactiveModulesInterface;
use App\Application\PersonalData\DTOs\DataExportCopyDTO;
use App\Application\PersonalData\DTOs\DataExportStateDTO;
use App\Application\PersonalData\Services\DataExportsInterface;
use App\Application\PersonalData\Services\PersonalDataSourceRegistryInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Infrastructure\PersonalData\ModuleLabels;
use Throwable;

/**
 * What the account settings page gets about the copies of the account's own data (core#1058): dates, the
 * signed address to download it and the names of the modules a copy leaves out, or that did not say what
 * they keep, told before asking for one too. Null while impersonating.
 */
final readonly class OwnDataExport
{
    public function __construct(
        private DataExportsInterface $exports,
        private InactiveModulesInterface $inactiveModules,
        private PersonalDataSourceRegistryInterface $sources,
        private ModuleLabels $modules,
        private TimezoneServiceInterface $timezone,
    ) {}

    /**
     * @return array{status: string|null, fileGone: bool, requestedAt: string|null, availableAt: string|null, copy: array{url: string, expiresAt: string|null, readyAt: string|null, missingModules: list<string>, undeclaredModules: list<string>}|null, missingModules: list<string>, undeclaredModules: list<string>}|null
     */
    public function for(string $userId): ?array
    {
        $state = $this->exports->stateFor($userId);

        if (! $state instanceof DataExportStateDTO) {
            return null;
        }

        $copy = $state->copy;

        return [
            'status' => $state->status?->value,
            'fileGone' => $state->fileGone,
            'requestedAt' => $this->timezone->iso($state->requestedAt),
            'availableAt' => $this->timezone->iso($state->availableAt),
            'copy' => $copy instanceof DataExportCopyDTO ? [
                'url' => DataExportLinks::download($copy->id, $copy->expiresAt),
                'readyAt' => $this->timezone->iso($copy->readyAt),
                'expiresAt' => $this->timezone->iso($copy->expiresAt),
                'missingModules' => $this->modules->of($copy->inactiveModules),
                'undeclaredModules' => $this->modules->of($copy->undeclaredModules),
            ] : null,
            ...$this->notCoveredNow(),
        ];
    }

    /**
     * As the reader tells them when a copy is prepared.
     *
     * @return array{missingModules: list<string>, undeclaredModules: list<string>}
     */
    private function notCoveredNow(): array
    {
        try {
            $inactive = $this->inactiveModules->names();

            return [
                'missingModules' => $this->modules->of($inactive),
                'undeclaredModules' => $this->modules->of(array_values(array_diff($this->sources->undeclaredModules(), $inactive))),
            ];
        } catch (Throwable) {
            // A copy asked for now would fail and say so: nothing to announce here
            return ['missingModules' => [], 'undeclaredModules' => []];
        }
    }
}
