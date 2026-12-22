<?php

declare(strict_types=1);

namespace App\Domain\PeriodActivities;

/**
 * The rules an activity must keep to be reported (core#1021), so a broken one can be found from the
 * log: the value is what the warning carries next to the activity's id.
 */
enum PeriodActivityRule: string
{
    case UnstableId = 'unstable_id';
    case BlankTitle = 'blank_title';
    case EndsBeforeStart = 'ends_before_start';
    /** The event it belongs to is not named by a UUID */
    case InvalidEventId = 'invalid_event_id';
    /** An event that says it belongs to another event */
    case EventInsideEvent = 'event_inside_event';
    /** A person given by something that is not an account's UUID */
    case InvalidAccountId = 'invalid_account_id';
    case NegativePeople = 'negative_people';
    case NegativePrice = 'negative_price';
    /** A price with neither amount known: the activity has no price instead */
    case NoKnownPrice = 'no_known_price';
    case UnstableCampaignId = 'unstable_campaign_id';
    case BlankCampaignTitle = 'blank_campaign_title';
    case UnstableGameSystemId = 'unstable_game_system_id';
    case BlankGameSystemName = 'blank_game_system_name';
}
