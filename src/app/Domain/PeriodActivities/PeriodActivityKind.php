<?php

declare(strict_types=1);

namespace App\Domain\PeriodActivities;

/**
 * What an activity held in a period is (core#1021). A new kind is added here when a module needs
 * one; existing values never change, since consumers store them.
 */
enum PeriodActivityKind: string
{
    case Event = 'event';
    case Tournament = 'tournament';
    /** One session of a campaign: the campaign itself is never an activity, it groups its sessions */
    case CampaignSession = 'campaign_session';
    /** A game played on its own */
    case GameSession = 'game_session';
}
