<?php

declare(strict_types=1);

namespace App\Application\SystemErrors\Services;

/**
 * What whoever looks after the site does with the server errors (core#955), from the panel's
 * «Errores» page. Changes are kept apart from the request's transaction, as the errors are, so every
 * change is refused (false) while impersonating, in either mode.
 */
interface SystemErrorsInterface
{
    /** Who sees the page and hears of new errors; no role holds it by default */
    public const string PERMISSION = 'system_errors.view';

    /** Open → resolved; told again if it happens again. False when it was already resolved or is gone */
    public function markResolved(string $id): bool;

    /** Never told again, though still counted. False when it was already ignored or is gone */
    public function ignore(string $id): bool;

    /** Resolved or ignored → open; its repetitions count from now. False when it was open or is gone */
    public function reopen(string $id): bool;

    /** Deletes resolved or ignored errors not seen for SystemErrorRules::PRUNE_AFTER_DAYS; how many */
    public function prune(): int;
}
