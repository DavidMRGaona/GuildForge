<?php

declare(strict_types=1);

namespace App\Notifications\PersonalData;

/**
 * The copy could not be prepared: another one may be asked for right away. Never says what failed; the
 * administration sees it in the panel.
 */
final class DataExportFailedNotification extends DataExportNotification
{
    protected function type(): string
    {
        return 'failed';
    }

    protected function notYouKey(): string
    {
        return 'not_asked';
    }
}
