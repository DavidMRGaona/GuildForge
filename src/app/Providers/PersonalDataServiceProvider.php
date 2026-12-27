<?php

declare(strict_types=1);

namespace App\Providers;

use App\Application\Modules\Services\InactiveModulesInterface;
use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\PersonalData\Services\DataExportsInterface;
use App\Application\PersonalData\Services\PersonalDataArchiveBuilderInterface;
use App\Application\PersonalData\Services\PersonalDataBatchReaderInterface;
use App\Application\PersonalData\Services\PersonalDataReaderInterface;
use App\Application\PersonalData\Services\PersonalDataRequestsInterface;
use App\Application\PersonalData\Services\PersonalDataSourceRegistryInterface;
use App\Domain\Events\UserAnonymized;
use App\Domain\Events\UserDeactivated;
use App\Domain\Events\UserPasswordChanged;
use App\Infrastructure\Modules\Services\InactiveModules;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\Exports\AccountPasswordMark;
use App\Infrastructure\PersonalData\Exports\DataExports;
use App\Infrastructure\PersonalData\Exports\ForgetAccountDataExports;
use App\Infrastructure\PersonalData\Exports\PersonalDataArchiveBuilder;
use App\Infrastructure\PersonalData\Observers\ForgetPasswordResetLinks;
use App\Infrastructure\PersonalData\PersonalDataReader;
use App\Infrastructure\PersonalData\PersonalDataSourceRegistry;
use App\Infrastructure\PersonalData\Requests\AddressMark;
use App\Infrastructure\PersonalData\Requests\PersonalDataRequests;
use App\Infrastructure\PersonalData\SourceReadingWatch;
use App\Infrastructure\PersonalData\Sources\AccountPersonalDataSource;
use App\Infrastructure\PersonalData\Sources\DataExportsPersonalDataSource;
use App\Infrastructure\PersonalData\Sources\DataRequestsPersonalDataSource;
use App\Infrastructure\PersonalData\Sources\EmailLogPersonalDataSource;
use App\Infrastructure\PersonalData\Sources\ImpersonationsPersonalDataSource;
use App\Infrastructure\PersonalData\Sources\LegalPageVersionsPersonalDataSource;
use App\Infrastructure\PersonalData\Sources\MailPreferencesPersonalDataSource;
use App\Infrastructure\PersonalData\Sources\MailSubjectMutesPersonalDataSource;
use App\Infrastructure\PersonalData\Sources\PrivateMessagesPersonalDataSource;
use App\Infrastructure\PersonalData\Sources\ProposalsPersonalDataSource;
use App\Infrastructure\PersonalData\Sources\PublicProfilePersonalDataSource;
use App\Infrastructure\PersonalData\Sources\RoleHistoryPersonalDataSource;
use App\Infrastructure\PersonalData\Sources\SiteNotificationsPersonalDataSource;
use App\Infrastructure\PersonalData\Sources\TwoFactorPersonalDataSource;
use App\Infrastructure\PersonalData\Sources\WebPushPersonalDataSource;
use Illuminate\Support\Facades\Event;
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
        RoleHistoryPersonalDataSource::class,
        LegalPageVersionsPersonalDataSource::class,
        TwoFactorPersonalDataSource::class,
        DataExportsPersonalDataSource::class,
        EmailLogPersonalDataSource::class,
        DataRequestsPersonalDataSource::class,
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
        // The same one, one batch at a time (core#1093)
        $this->app->bind(PersonalDataBatchReaderInterface::class, static function ($app): PersonalDataBatchReaderInterface {
            $reader = $app->make(PersonalDataReaderInterface::class);

            return $reader instanceof PersonalDataBatchReaderInterface ? $reader : $app->make(PersonalDataReader::class);
        });
        // What the process is reading when it dies: one per process
        $this->app->singleton(SourceReadingWatch::class);
        $this->app->scoped(InactiveModulesInterface::class, InactiveModules::class);
        // The ZIP of a person's data (core#1058); not kept, since it uses the scoped reader
        $this->app->bind(PersonalDataArchiveBuilderInterface::class, PersonalDataArchiveBuilder::class);
        // «Descargar mis datos» (core#1058); not kept either: the impersonation it asks about is scoped
        $this->app->bind(DataExportsInterface::class, DataExports::class);
        $this->app->bind(AccountPasswordMark::class, static fn (): AccountPasswordMark => new AccountPasswordMark((string) config('app.key')));
        // «Datos personales» (core#1059); not kept: impersonation and the reader are scoped
        $this->app->bind(PersonalDataRequestsInterface::class, PersonalDataRequests::class);
        // The log of what the administration does with somebody's data (core#1059)
        $this->app->bind(AddressMark::class, static fn (): AddressMark => new AddressMark(
            (string) config('app.key'),
            array_values(array_filter((array) config('app.previous_keys', []), is_string(...))),
        ));
    }

    public function boot(): void
    {
        UserModel::observe(ForgetPasswordResetLinks::class);
        // Nobody could download them any more, or somebody else might (core#1058)
        Event::listen([UserDeactivated::class, UserAnonymized::class, UserPasswordChanged::class], ForgetAccountDataExports::class);
    }
}
