<?php

declare(strict_types=1);

namespace App\Domain\AccountDeletion;

final class AccountDeletionRules
{
    /** Days before an account's data goes when the administration is reminded of modules that would keep theirs */
    public const int MODULES_REMINDER_DAYS = 3;

    /** Hour of the display zone of the daily runs that send mail: accounts nobody uses (core#1060), then the ones deactivated (core#1265) */
    public const string INACTIVITY_RUN_TIME = '09:30';

    /**
     * Mails of one run at most, between deactivations and warnings, tries that fail included. The accounts
     * that existed when their use began to be written down reach the end of the period on the same day: all
     * at once they would use up the site's mail quota.
     */
    public const int INACTIVITY_MAILS_PER_RUN = 100;

    /**
     * Days after a notice to the administration (core#1265), or a warning to an account nobody uses (core#1270),
     * left without a bounce to take it as arrived: providers tell within a couple of days, and the mail log may be emptied before the notice comes true
     */
    public const int NOTICE_ARRIVED_AFTER_DAYS = 3;

    /** Days after a notice to the administration that reached nobody until another one goes (core#1265): an address that bounces is not written to every day */
    public const int BOUNCED_NOTICE_AGAIN_AFTER_DAYS = 7;

    /** Days after the day it named that a warning still counts; past them, the account is warned again */
    public const int INACTIVITY_NOTICE_COUNTS_FOR_DAYS = 30;
}
