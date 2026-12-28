<?php

declare(strict_types=1);

namespace App\Application\Modules\Services;

use App\Domain\Modules\Entities\Module;
use App\Domain\Modules\ValueObjects\ModuleName;

/**
 * The modules uninstalled without deleting their data, when some of it may be about people
 * (core#1070). Their tables stay but nothing of them is left to export or erase it, so whoever reads
 * every module names them through InactiveModulesInterface. Written only by the module manager: the
 * note in the same transaction that takes the module away.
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
     * behind. False only when it says it keeps nothing about people, or was never installed (nor
     * uninstalled before with its data). One that does not say it counts as true even without tables,
     * since sending data to another service is keeping it (core#1083). Ask while its files are there.
     *
     * @param  bool  $withoutAsking  Run none of its code: one that was installed counts as true (core#1391)
     */
    public function mayLeavePersonalData(Module $module, bool $withoutAsking = false): bool;

    /**
     * Module name => the version of the module whose data stayed (core#1288). Only the ones it is known of: a
     * module uninstalled before it was noted is in labels() and not here. Throws like labels().
     *
     * @return array<string, string>
     */
    public function versions(): array;

    /**
     * @param  string|null  $version  the one whose data stays, null when nobody knows
     */
    public function remember(Module $module, ?string $version): void;

    public function forget(ModuleName $name): void;
}
