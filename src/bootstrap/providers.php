<?php

declare(strict_types=1);

use App\Infrastructure\Mail\Providers\DynamicMailServiceProvider;
use App\Providers\AccountDeletionServiceProvider;
use App\Providers\ActivityServiceProvider;
use App\Providers\AnalyticsServiceProvider;
use App\Providers\AnnouncedContentServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\AuthorizationServiceProvider;
use App\Providers\BotsServiceProvider;
use App\Providers\EditableMailsServiceProvider;
use App\Providers\EventChangesServiceProvider;
use App\Providers\Filament\AdminPanelProvider;
use App\Providers\ImpersonationServiceProvider;
use App\Providers\KnowledgeServiceProvider;
use App\Providers\LinkingServiceProvider;
use App\Providers\MailPreferencesServiceProvider;
use App\Providers\MediaServiceProvider;
use App\Providers\MessagingServiceProvider;
use App\Providers\PaymentsServiceProvider;
use App\Providers\PeriodActivitiesServiceProvider;
use App\Providers\PeriodTotalsServiceProvider;
use App\Providers\PersonalDataServiceProvider;
use App\Providers\ProfilesServiceProvider;
use App\Providers\ProposalsServiceProvider;
use App\Providers\PublicationServiceProvider;
use App\Providers\RealtimeServiceProvider;
use App\Providers\SearchServiceProvider;
use App\Providers\SiteBlocksServiceProvider;
use App\Providers\SiteNotificationsServiceProvider;
use App\Providers\SpreadsheetsServiceProvider;
use App\Providers\SystemErrorsServiceProvider;
use App\Providers\TwoFactorServiceProvider;
use App\Providers\WebAppServiceProvider;
use App\Providers\WebPushServiceProvider;

return [
    AccountDeletionServiceProvider::class,
    ActivityServiceProvider::class,
    AnalyticsServiceProvider::class,
    AnnouncedContentServiceProvider::class,
    AppServiceProvider::class,
    AuthorizationServiceProvider::class,
    BotsServiceProvider::class,
    DynamicMailServiceProvider::class,
    EditableMailsServiceProvider::class,
    AdminPanelProvider::class,
    ImpersonationServiceProvider::class,
    KnowledgeServiceProvider::class,
    LinkingServiceProvider::class,
    MailPreferencesServiceProvider::class,
    MediaServiceProvider::class,
    MessagingServiceProvider::class,
    PaymentsServiceProvider::class,
    PeriodActivitiesServiceProvider::class,
    PeriodTotalsServiceProvider::class,
    PersonalDataServiceProvider::class,
    ProfilesServiceProvider::class,
    ProposalsServiceProvider::class,
    PublicationServiceProvider::class,
    EventChangesServiceProvider::class,
    RealtimeServiceProvider::class,
    SearchServiceProvider::class,
    SiteBlocksServiceProvider::class,
    SiteNotificationsServiceProvider::class,
    SpreadsheetsServiceProvider::class,
    SystemErrorsServiceProvider::class,
    TwoFactorServiceProvider::class,
    WebAppServiceProvider::class,
    WebPushServiceProvider::class,
];
