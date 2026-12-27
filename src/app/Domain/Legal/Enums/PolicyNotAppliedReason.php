<?php

declare(strict_types=1);

namespace App\Domain\Legal\Enums;

/**
 * Why the assembled privacy policy was not applied (core#1286).
 */
enum PolicyNotAppliedReason: string
{
    /** It could not be put together: its process failed or answered nothing that can be read */
    case NotAssembled = 'not_assembled';

    /** Somebody else is putting it together, and it took longer than this request can wait */
    case Busy = 'busy';

    /** The installed modules could not be read, so nobody knows what is missing from the text */
    case ModulesUnread = 'modules_unread';

    /** What would be applied is not what the person was looking at */
    case Changed = 'changed';

    /** Something is missing from the text and nobody said they know */
    case GapsNotAccepted = 'gaps_not_accepted';
}
