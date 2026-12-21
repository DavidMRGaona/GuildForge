<?php

declare(strict_types=1);

namespace App\Application\Modules\Services;

/**
 * Installed modules that are not running now (core#1055): disabled, or enabled but refused as
 * incompatible with this core. Their tables are still there, yet nothing of theirs is loaded, so
 * whoever reads every module (the personal data reader) must say they were left out.
 */
interface InactiveModulesInterface
{
    /**
     * Module names, sorted. Throws when the modules cannot be read: never an empty list for a failure.
     *
     * @return list<string>
     */
    public function names(): array;
}
