<?php

declare(strict_types=1);

namespace App\Providers;

use App\Application\Mail\Contracts\MailDeliveryRuleInterface;
use App\Application\Mail\Services\MailCategoryOptOutStatisticsInterface;
use App\Application\Mail\Services\MailCategoryRegistryInterface;
use App\Application\Mail\Services\MailDigestServiceInterface;
use App\Application\Mail\Services\MailPauseServiceInterface;
use App\Application\Mail\Services\MailPreferenceServiceInterface;
use App\Application\Mail\Services\MailSubjectLinkMuteInterface;
use App\Application\Mail\Services\MailSubjectMuteServiceInterface;
use App\Application\Mail\Services\MailSubjectTitleSourceRegistryInterface;
use App\Application\Mail\Services\MailUnsubscribeLinksInterface;
use App\Domain\Mail\Repositories\MailDigestItemRepositoryInterface;
use App\Domain\Mail\Repositories\MailPauseRepositoryInterface;
use App\Domain\Mail\Repositories\MailPreferenceRepositoryInterface;
use App\Domain\Mail\Repositories\MailSubjectMuteRepositoryInterface;
use App\Domain\SiteNotifications\Repositories\SiteNotificationPreferenceRepositoryInterface;
use App\Domain\WebPush\Repositories\WebPushPreferenceRepositoryInterface;
use App\Infrastructure\Mail\Channels\PreferenceAwareMailChannel;
use App\Infrastructure\Mail\Digest\MailDigestService;
use App\Infrastructure\Mail\Footer\CurrentMailFooter;
use App\Infrastructure\Mail\Listeners\FilterMailByPreferences;
use App\Infrastructure\Mail\Preferences\CoreMailCategories;
use App\Infrastructure\Mail\Preferences\EffectiveMailDelivery;
use App\Infrastructure\Mail\Preferences\MailCategoryOptOutStatistics;
use App\Infrastructure\Mail\Preferences\MailCategoryRegistry;
use App\Infrastructure\Mail\Preferences\MailDeliveryCheck;
use App\Infrastructure\Mail\Preferences\MailPauseService;
use App\Infrastructure\Mail\Preferences\MailPreferenceService;
use App\Infrastructure\Mail\Preferences\MailSubjectLinkMute;
use App\Infrastructure\Mail\Preferences\MailSubjectMuteService;
use App\Infrastructure\Mail\Preferences\MailSubjectTitleSourceRegistry;
use App\Infrastructure\Mail\Preferences\ModuleMailSubjectTitles;
use App\Infrastructure\Mail\Preferences\Rules\CategoryPreferenceRule;
use App\Infrastructure\Mail\Preferences\Rules\MutedSubjectRule;
use App\Infrastructure\Mail\Preferences\Rules\PausedMailRule;
use App\Infrastructure\Mail\Unsubscribe\SignedMailUnsubscribeLinks;
use App\Infrastructure\Persistence\Eloquent\Repositories\EloquentMailDigestItemRepository;
use App\Infrastructure\Persistence\Eloquent\Repositories\EloquentMailPauseRepository;
use App\Infrastructure\Persistence\Eloquent\Repositories\EloquentMailPreferenceRepository;
use App\Infrastructure\Persistence\Eloquent\Repositories\EloquentMailSubjectMuteRepository;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

/**
 * Mail categories and each person's choice of which optional mail they receive.
 */
final class MailPreferencesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Modules add theirs through ModuleServiceProvider::registerMailCategories(); a
        // malformed category fails loudly in local and testing, and is skipped elsewhere
        $this->app->singleton(MailCategoryRegistryInterface::class, function (Application $app): MailCategoryRegistry {
            $registry = new MailCategoryRegistry(rejectsInvalidCategories: $app->environment('local', 'testing'));
            CoreMailCategories::register($registry);

            return $registry;
        });

        $this->app->bind(MailPreferenceRepositoryInterface::class, EloquentMailPreferenceRepository::class);

        // Another reason to hold optional mail back is one more tagged rule
        $this->app->bind(MailPauseRepositoryInterface::class, EloquentMailPauseRepository::class);
        $this->app->bind(MailPauseServiceInterface::class, MailPauseService::class);
        // Things muted from a mail footer (core#334)
        $this->app->bind(MailSubjectMuteRepositoryInterface::class, EloquentMailSubjectMuteRepository::class);
        $this->app->bind(MailSubjectMuteServiceInterface::class, MailSubjectMuteService::class);
        $this->app->bind(MailSubjectLinkMuteInterface::class, MailSubjectLinkMute::class);
        // What the muted things of a module are called now (core#1229): modules fill the registry
        // through ModuleServiceProvider::registerMailSubjectTitleSources()
        $this->app->singleton(MailSubjectTitleSourceRegistryInterface::class, MailSubjectTitleSourceRegistry::class);
        $this->app->bind(ModuleMailSubjectTitles::class, static fn (Application $app): ModuleMailSubjectTitles => new ModuleMailSubjectTitles(
            $app->make(MailSubjectTitleSourceRegistryInterface::class),
            $app,
            new DailyWarnings('mail_subject_titles:warned:', static fn (): Cache => $app->make(Cache::class)),
        ));
        $this->app->tag([CategoryPreferenceRule::class, PausedMailRule::class, MutedSubjectRule::class], MailDeliveryRuleInterface::TAG);
        $this->app->bind(MailDeliveryCheck::class, fn (Application $app): MailDeliveryCheck => new MailDeliveryCheck(
            $app->tagged(MailDeliveryRuleInterface::TAG),
        ));
        $this->app->bind(MailPreferenceServiceInterface::class, fn (Application $app): MailPreferenceService => new MailPreferenceService(
            $app->make(MailCategoryRegistryInterface::class),
            $app->make(MailPreferenceRepositoryInterface::class),
            $app->make(EffectiveMailDelivery::class),
            $app->make(MailDeliveryCheck::class),
            $app->make(SiteNotificationPreferenceRepositoryInterface::class),
            $app->make(WebPushPreferenceRepositoryInterface::class),
        ));

        $this->app->bind(MailCategoryOptOutStatisticsInterface::class, MailCategoryOptOutStatistics::class);

        // Daily digest of the digestible categories (core#333): kept after every rule let it through
        $this->app->bind(MailDigestItemRepositoryInterface::class, EloquentMailDigestItemRepository::class);
        $this->app->bind(MailDigestServiceInterface::class, MailDigestService::class);

        $this->app->scoped(FilterMailByPreferences::class);

        // Footer and List-Unsubscribe headers of every mail to an account (core#330)
        $this->app->bind(MailUnsubscribeLinksInterface::class, SignedMailUnsubscribeLinks::class);
        $this->app->singleton(CurrentMailFooter::class);
        $this->app->bind(MailChannel::class, PreferenceAwareMailChannel::class);
    }

    public function boot(): void
    {
        Event::listen(NotificationSending::class, FilterMailByPreferences::class);

        // The HTML and text templates of the core both draw the footer from it
        View::composer('mail::message', static function (ViewContract $view): void {
            $view->with('mailFooter', app(CurrentMailFooter::class)->current());
        });
    }
}
