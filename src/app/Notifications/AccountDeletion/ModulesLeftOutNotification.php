<?php

declare(strict_types=1);

namespace App\Notifications\AccountDeletion;

/**
 * Accounts were anonymized and some modules did not follow (core#1057): those modules keep their data, or
 * may keep some.
 */
final class ModulesLeftOutNotification extends UncoveredModulesNotification
{
    protected function type(): string
    {
        return 'modules_left_out';
    }
}
