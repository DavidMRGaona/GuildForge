<?php

declare(strict_types=1);

use App\Domain\AccountDeletion\AccountDeletionRules;
use App\Domain\SystemErrors\SystemErrorRules;
use App\Infrastructure\Updates\Jobs\CheckModuleUpdatesJob;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Detect new module releases daily so the admin panel shows them without a manual check
Schedule::job(new CheckModuleUpdatesJob)
    ->dailyAt('04:00')
    ->name(CheckModuleUpdatesJob::class)
    ->withoutOverlapping();

// A failed queued notification keeps its payload (recipient, links with tokens): drop it after 14 days
Schedule::command('queue:prune-failed --hours=336')
    ->daily()
    ->withoutOverlapping();

// Anonymous help centre metrics only matter for a while: drop old votes and failed searches
Schedule::command('knowledge:prune-metrics')
    ->daily()
    ->withoutOverlapping();

// Anonymous site search metrics only matter for a while: drop old searches without results
Schedule::command('search:prune-metrics')
    ->daily()
    ->withoutOverlapping();

// Rebuild the help catalog and its search index daily, so an index left stale by a search engine outage heals on its own
Schedule::command('knowledge:sync')
    ->daily()
    ->withoutOverlapping();

// Rebuild the site search documents daily: picks up bulk changes the observers miss and heals an index left stale by an outage
Schedule::command('search:sync')
    ->daily()
    ->withoutOverlapping();

// Reconcile the media library index daily: picks up uploads and changes the observers miss, and only a
// complete Cloudinary listing adds or removes files
Schedule::command('media:sync')
    ->daily()
    ->withoutOverlapping();

// Daily mail digests (core#333): asked every hour, each run sends what was kept before the last
// digest hour of the display zone, so a missed run is caught up and a repeated one sends nothing
Schedule::command('mail:send-digests')
    ->hourlyAt(5)
    ->withoutOverlapping();

// Browser push (core#803): subscriptions nothing used for 90 days
Schedule::command('web-push:prune')
    ->daily()
    ->withoutOverlapping();

// Notification centre (core#491): read notices go after 90 days and unread ones after 180
Schedule::command('site-notifications:prune')
    ->daily()
    ->withoutOverlapping();

// Notices that name somebody erased while they were being stored (core#1216): only what the check made
// then could not see to the end. A little before the daily digests, so none of it goes out in a mail
Schedule::command('site-notifications:recheck-people')
    ->hourlyAt(2)
    ->withoutOverlapping(55);

// Server errors (core#955): the request or job that failed only writes the error; this tells about new
// ones and resolved ones that came back, with an hourly limit
Schedule::command('system-errors:notify')
    ->everyFiveMinutes()
    ->withoutOverlapping();

// Server errors (core#955): one summary a day of the open ones that happened again, at the display zone's hour
Schedule::command('system-errors:summarize')
    ->dailyAt(SystemErrorRules::SUMMARY_TIME)
    ->timezone((string) config('app.display_timezone'))
    ->withoutOverlapping();

// Server errors (core#955): resolved or ignored ones not seen for 90 days go
Schedule::command('system-errors:prune')
    ->daily()
    ->withoutOverlapping();

// Private messages (core#905): conversations closed 180 days ago go
Schedule::command('messages:prune')
    ->daily()
    ->withoutOverlapping();

// Leaving the site (core#1057): accounts whose grace period ended are anonymized; one that fails waits for tomorrow
Schedule::command('accounts:complete-deletions')
    ->daily()
    ->withoutOverlapping();

// Accounts nobody uses (core#1060): warned and, once their period is over, deactivated. Both send mail, so it
// runs at a reasonable hour of the display zone
Schedule::command('accounts:sweep-inactive')
    ->dailyAt(AccountDeletionRules::INACTIVITY_RUN_TIME)
    ->timezone((string) config('app.display_timezone'))
    ->withoutOverlapping();

// Accounts the administration deactivated (core#1265): it is told of the ones about to be anonymized and, once
// their period is over, they are. After the ones nobody uses, which need the mail limit more
Schedule::command('accounts:sweep-deactivated')
    ->dailyAt(AccountDeletionRules::INACTIVITY_RUN_TIME)
    ->timezone((string) config('app.display_timezone'))
    ->withoutOverlapping();

// Copies of people's data (core#1058): the file and its row go a week after it was ready
Schedule::command('personal-data:prune-exports')
    ->hourly()
    ->withoutOverlapping(55);

// What the administration did with people's data (core#1059): each entry goes after its own period
Schedule::command('personal-data:prune-requests')
    ->daily()
    ->withoutOverlapping();

// Role history and impersonations (core#1266): each entry goes after the period set in the privacy settings
Schedule::command('internal-logs:prune')
    ->daily()
    ->withoutOverlapping();

// Log of mails sent (core#1140): each one goes after the period set in the privacy settings
Schedule::command('mail:prune-log')
    ->daily()
    ->withoutOverlapping();

// Privacy policy (core#1288): what each installed module says now is kept, for when its code is not there to say it
Schedule::command('privacy-policy:keep-pieces')
    ->daily()
    ->withoutOverlapping();

// And whether the applied policy still fits the site (core#1287). After the copies above, which it may use, and what
// finds a change of the core's own text once a new version is deployed
Schedule::command('privacy-policy:review')
    ->daily()
    ->withoutOverlapping();

// Cache kept in the database (core#1170): what expired goes, and with it the short-lived traces of whoever
// did not come back, such as a digest of their address in a rate limit
Schedule::command('cache:prune-expired')
    ->daily()
    ->withoutOverlapping();

// Links to reset a password (core#1204): the expired ones go, and with them the address each was asked for
Schedule::command('auth:clear-resets')
    ->daily()
    ->withoutOverlapping();

// Proposals from the web (core#570): rejected ones go after the days the proposals settings keep them,
// and unapproved ones left in anonymized accounts go at once (core#1221)
Schedule::command('proposals:purge-rejected')
    ->daily()
    ->withoutOverlapping();

// Public profiles (core#740): accounts left without their row (older ones, a failed creation) get it
Schedule::command('profiles:create-missing')
    ->daily()
    ->withoutOverlapping();

// Livewire temporary uploads (core#827): files left by a closed dialog or tab, which may hold personal data,
// after six hours. The lock lasts 55 minutes, so a run that dies midway never skips the next ones
Schedule::command('uploads:prune-temporary')
    ->hourly()
    ->withoutOverlapping(55);

// Private files (core#1148): copies of private documents that a killed process left in the temporary folder
Schedule::command('private-files:prune-copies')
    ->hourly()
    ->withoutOverlapping(55);

// Legal pages (core#1286): a version of each page that shows something else than its last version, for what
// changes with nobody saving it (a period, the analytics tool, a module)
Schedule::command('legal-pages:review-versions')
    ->daily()
    ->withoutOverlapping();
