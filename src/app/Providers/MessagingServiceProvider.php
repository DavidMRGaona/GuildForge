<?php

declare(strict_types=1);

namespace App\Providers;

use App\Application\Messaging\Services\ConversationAccessInterface;
use App\Application\Messaging\Services\ConversationContextRegistryInterface;
use App\Application\Messaging\Services\ConversationNoticesInterface;
use App\Application\Messaging\Services\ConversationPartyRegistryInterface;
use App\Application\Messaging\Services\ConversationReaderInterface;
use App\Application\Messaging\Services\ConversationServiceInterface;
use App\Application\Messaging\Services\ConversationViewInterface;
use App\Application\Messaging\Services\MessageModerationInterface;
use App\Application\Messaging\Services\MessageReportsInterface;
use App\Application\Messaging\Services\MessagingErasureInterface;
use App\Application\Messaging\Services\MessagingLinksInterface;
use App\Application\Messaging\Services\MessagingPeopleInterface;
use App\Application\Messaging\Services\MessagingPreferencesInterface;
use App\Application\Messaging\Services\MessagingSettingsServiceInterface;
use App\Application\Messaging\Services\PersonalMessagingInterface;
use App\Application\Messaging\Services\PrivateMessagesInterface;
use App\Application\Messaging\Services\UserBlocksInterface;
use App\Domain\Messaging\MessagingRules;
use App\Infrastructure\Messaging\Registries\ConversationContextRegistry;
use App\Infrastructure\Messaging\Registries\ConversationPartyRegistry;
use App\Infrastructure\Messaging\Services\ConversationAccess;
use App\Infrastructure\Messaging\Services\ConversationContexts;
use App\Infrastructure\Messaging\Services\ConversationNotices;
use App\Infrastructure\Messaging\Services\ConversationParties;
use App\Infrastructure\Messaging\Services\ConversationReader;
use App\Infrastructure\Messaging\Services\ConversationService;
use App\Infrastructure\Messaging\Services\ConversationView;
use App\Infrastructure\Messaging\Services\MessageModeration;
use App\Infrastructure\Messaging\Services\MessageReports;
use App\Infrastructure\Messaging\Services\MessagingErasure;
use App\Infrastructure\Messaging\Services\MessagingLinks;
use App\Infrastructure\Messaging\Services\MessagingPeople;
use App\Infrastructure\Messaging\Services\MessagingPreferences;
use App\Infrastructure\Messaging\Services\MessagingSettingsService;
use App\Infrastructure\Messaging\Services\PersonalMessaging;
use App\Infrastructure\Messaging\Services\PrivateMessages;
use App\Infrastructure\Messaging\Services\UserBlocks;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Private messaging (core#901): conversations between people, and from core#905 about something a
 * module owns. Only participants read a conversation.
 */
final class MessagingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(MessagingSettingsServiceInterface::class, MessagingSettingsService::class);
        $this->app->bind(ConversationAccessInterface::class, ConversationAccess::class);
        $this->app->bind(PrivateMessagesInterface::class, PrivateMessages::class);
        $this->app->bind(ConversationReaderInterface::class, ConversationReader::class);
        $this->app->bind(MessagingPeopleInterface::class, MessagingPeople::class);
        $this->app->bind(MessagingErasureInterface::class, MessagingErasure::class);
        $this->app->bind(UserBlocksInterface::class, UserBlocks::class);
        $this->app->bind(MessagingPreferencesInterface::class, MessagingPreferences::class);
        $this->app->bind(PersonalMessagingInterface::class, PersonalMessaging::class);
        $this->app->bind(ConversationNoticesInterface::class, ConversationNotices::class);
        // Module contributions (core#905): classes kept for the process, instances per request or job
        $this->app->singleton(ConversationContextRegistryInterface::class, ConversationContextRegistry::class);
        $this->app->singleton(ConversationPartyRegistryInterface::class, ConversationPartyRegistry::class);
        $this->app->scoped(ConversationContexts::class);
        $this->app->scoped(ConversationParties::class);
        $this->app->bind(ConversationServiceInterface::class, ConversationService::class);
        $this->app->bind(ConversationViewInterface::class, ConversationView::class);
        $this->app->bind(MessagingLinksInterface::class, MessagingLinks::class);
        $this->app->bind(MessageReportsInterface::class, MessageReports::class);
        $this->app->bind(MessageModerationInterface::class, MessageModeration::class);
    }

    public function boot(): void
    {
        // Every message, in every conversation, per account (with the routes in ThrottleWhereListed)
        RateLimiter::for(
            'messages-post',
            static fn (Request $request): array => [
                Limit::perMinute(MessagingRules::MESSAGES_PER_MINUTE)->by('user:'.self::key($request)),
                Limit::perHour(MessagingRules::MESSAGES_PER_HOUR)->by('user-hour:'.self::key($request)),
            ]
        );
        // Opening conversations, on top of the five a day the service counts
        RateLimiter::for(
            'messages-start',
            static fn (Request $request): Limit => Limit::perMinute(5)->by('user:'.self::key($request))
        );
        // The people search, asked while typing
        RateLimiter::for(
            'messages-people',
            static fn (Request $request): Limit => Limit::perMinute(60)->by('user:'.self::key($request))
        );
        // Blocking, unblocking and «Quién puede escribirme»
        RateLimiter::for(
            'messages-blocks',
            static fn (Request $request): Limit => Limit::perMinute(20)->by('user:'.self::key($request))
        );
        // Reporting messages (core#906)
        RateLimiter::for(
            'messages-reports',
            static fn (Request $request): array => [
                Limit::perMinute(MessagingRules::REPORTS_PER_MINUTE)->by('user:'.self::key($request)),
                Limit::perHour(MessagingRules::REPORTS_PER_HOUR)->by('user-hour:'.self::key($request)),
            ]
        );
        // The counter of the header, asked with the bell's
        RateLimiter::for(
            'messages-counter',
            static fn (Request $request): Limit => Limit::perMinute(120)->by('user:'.self::key($request))
        );
    }

    private static function key(Request $request): string
    {
        return (string) ($request->user()?->getAuthIdentifier() ?? $request->ip());
    }
}
