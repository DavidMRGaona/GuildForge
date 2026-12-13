<?php

declare(strict_types=1);

namespace App\Providers;

use App\Application\Messaging\Services\ConversationAccessInterface;
use App\Application\Messaging\Services\ConversationReaderInterface;
use App\Application\Messaging\Services\MessagingErasureInterface;
use App\Application\Messaging\Services\MessagingPeopleInterface;
use App\Application\Messaging\Services\MessagingSettingsServiceInterface;
use App\Application\Messaging\Services\PrivateMessagesInterface;
use App\Infrastructure\Messaging\Services\ConversationAccess;
use App\Infrastructure\Messaging\Services\ConversationReader;
use App\Infrastructure\Messaging\Services\MessagingErasure;
use App\Infrastructure\Messaging\Services\MessagingPeople;
use App\Infrastructure\Messaging\Services\MessagingSettingsService;
use App\Infrastructure\Messaging\Services\PrivateMessages;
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
    }
}
