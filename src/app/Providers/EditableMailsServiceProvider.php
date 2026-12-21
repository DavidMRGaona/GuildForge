<?php

declare(strict_types=1);

namespace App\Providers;

use App\Application\Mail\Content\Services\EditableMailContentInterface;
use App\Application\Mail\Content\Services\EditableMailRegistryInterface;
use App\Application\Mail\Content\Services\MailContentStoreInterface;
use App\Infrastructure\Mail\Content\EditableMailContent;
use App\Infrastructure\Mail\Content\EditableMailRegistry;
use App\Infrastructure\Mail\Content\SettingsMailContentStore;
use App\Notifications\EditableMails\EventScheduleChangedEditableMail;
use App\Notifications\EditableMails\WelcomeEditableMail;
use Illuminate\Support\ServiceProvider;

/**
 * Editable mail content (core#1005): the registry of editable mails, filled with the core's own
 * here and with the modules' through `ModuleServiceProvider::registerEditableMails()`.
 */
final class EditableMailsServiceProvider extends ServiceProvider
{
    /** @var list<class-string> */
    public const array CORE_MAILS = [
        WelcomeEditableMail::class,
        EventScheduleChangedEditableMail::class,
    ];

    public function register(): void
    {
        $this->app->singleton(EditableMailRegistryInterface::class, static function ($app): EditableMailRegistry {
            $registry = new EditableMailRegistry($app);
            $registry->registerMany(self::CORE_MAILS);

            return $registry;
        });
        $this->app->bind(MailContentStoreInterface::class, SettingsMailContentStore::class);
        $this->app->bind(EditableMailContentInterface::class, EditableMailContent::class);
    }
}
