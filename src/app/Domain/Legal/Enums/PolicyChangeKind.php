<?php

declare(strict_types=1);

namespace App\Domain\Legal\Enums;

/**
 * What no longer fits between the applied privacy policy and the one that would come out now (core#1287).
 */
enum PolicyChangeKind: string
{
    /** The policy says nothing of a module it would talk about now */
    case ModuleAdded = 'module_added';

    /** The policy still talks about a module that has nothing to say now */
    case ModuleRemoved = 'module_removed';

    /** A module says something else now */
    case ModuleChanged = 'module_changed';

    /** A module is without text or cannot be trusted now, and it was not so when the policy was applied (PolicyGapReason) */
    case ModuleGap = 'module_gap';

    /** The text of the core, the same for every site */
    case SiteText = 'site_text';

    /** The site measures its use and the policy does not say it */
    case StatisticsAdded = 'statistics_added';

    /** The policy says that the site measures its use, and it does not any more */
    case StatisticsRemoved = 'statistics_removed';

    /** Another part of the use is measured now, or one no longer is */
    case StatisticsChanged = 'statistics_changed';

    /** The text is another, and there is no whole record of what the applied one was made of */
    case Unrecorded = 'unrecorded';
}
