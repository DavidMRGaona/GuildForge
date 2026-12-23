<?php

declare(strict_types=1);

namespace App\Providers;

use App\Application\Modules\Services\InactiveModulesInterface;
use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\PersonalData\Services\PersonalDataReaderInterface;
use App\Application\PersonalData\Services\PersonalDataSourceRegistryInterface;
use App\Infrastructure\Modules\Services\InactiveModules;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\Observers\ForgetPasswordResetLinks;
use App\Infrastructure\PersonalData\PersonalDataReader;
use App\Infrastructure\PersonalData\PersonalDataSourceRegistry;
use App\Infrastructure\PersonalData\Sources\AccountPersonalDataSource;
use App\Infrastructure\PersonalData\Sources\EmailLogPersonalDataSource;
use App\Infrastructure\PersonalData\Sources\ImpersonationsPersonalDataSource;
use App\Infrastructure\PersonalData\Sources\MailPreferencesPersonalDataSource;
use App\Infrastructure\PersonalData\Sources\MailSubjectMutesPersonalDataSource;
use App\Infrastructure\PersonalData\Sources\PrivateMessagesPersonalDataSource;
use App\Infrastructure\PersonalData\Sources\ProposalsPersonalDataSource;
use App\Infrastructure\PersonalData\Sources\PublicProfilePersonalDataSource;
use App\Infrastructure\PersonalData\Sources\SiteNotificationsPersonalDataSource;
use App\Infrastructure\PersonalData\Sources\TwoFactorPersonalDataSource;
use App\Infrastructure\PersonalData\Sources\WebPushPersonalDataSource;
use Illuminate\Support\ServiceProvider;

/**
 * The personal data contract (core#1055): the core and the modules say what personal data they keep,
 * hand it over and erase it. The registry is a singleton the modules fill while they boot; the reader
 * is scoped, so the sources it builds and the warnings it remembers in memory last one request or job.
 */
final class PersonalDataServiceProvider extends ServiceProvider
{
    /** @var list<class-string<PersonalDataSourceInterface>> */
    public const array CORE_SOURCES = [
        AccountPersonalDataSource::class,
        PublicProfilePersonalDataSource::class,
        MailPreferencesPersonalDataSource::class,
        MailSubjectMutesPersonalDataSource::class,
        SiteNotificationsPersonalDataSource::class,
        WebPushPersonalDataSource::class,
        PrivateMessagesPersonalDataSource::class,
        ProposalsPersonalDataSource::class,
        ImpersonationsPersonalDataSource::class,
        TwoFactorPersonalDataSource::class,
        EmailLogPersonalDataSource::class,
    ];

    public function register(): void
    {
        // Built by hand so the cache is only asked for when warning, not at boot
        $this->app->singleton(PersonalDataSourceRegistryInterface::class, static function ($app): PersonalDataSourceRegistry {
            $registry = new PersonalDataSourceRegistry($app);
            $registry->registerMany(self::CORE_SOURCES);

            return $registry;
        });
        $this->app->scoped(PersonalDataReaderInterface::class, PersonalDataReader::class);
        $this->app->scoped(InactiveModulesInterface::class, InactiveModules::class);
    }

    public function boot(): void
    {
        UserModel::observe(ForgetPasswordResetLinks::class);
    }
}
