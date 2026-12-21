<?php

declare(strict_types=1);

namespace App\Domain\EventChanges;

/**
 * The rules of the notices about a changed event (core#1027).
 */
final class EventChangeNoticeRules
{
    /**
     * How long after the last edit the notice waits: every edit starts it again, so a few
     * corrections in a row give one notice, and none when everything ends as it was.
     */
    public const int WAIT_MINUTES = 10;
}
