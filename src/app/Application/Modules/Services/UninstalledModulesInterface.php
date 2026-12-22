<?php

declare(strict_types=1);

namespace App\Application\Modules\Services;

use App\Domain\Modules\Entities\Module;
use App\Domain\Modules\ValueObjects\ModuleName;

/**
 * The modules uninstalled without deleting their data, when some of it may be about people
 * (core#1070). Their tables stay but nothing of them is left to export or erase it, so whoever reads
 * every module names them through InactiveModulesInterface. Written only by the module manager, in the
 * same transaction that takes the module away or turns it on again.
 */
interface UninstalledModulesInterface
{
    /**
     * Module name => the name people read, kept because the module is no longer there to say it.
     * Throws when they cannot be read: never an empty list for a failure.
     *
     * @return array<string, string>
     */
    public function labels(): array;

    /**
     * Whether uninstalling the module now, without deleting its data, may leave something about people
     * behind. False only when it is certain: it was never installed (nor uninstalled before with its
     * data), it says it keeps nothing about people, or it has no tables, no saved settings and no
     * personal data source. Whatever cannot be told counts as true. Ask while its files are there.
     */
    public function mayLeavePersonalData(Module $module): bool;

    public function remember(Module $module): void;

    public function forget(ModuleName $name): void;
}
