<?php

declare(strict_types=1);

namespace App\Providers;

use App\Application\Association\Fees\Contracts\FeeScheduleProviderInterface;
use App\Application\Association\Fees\Services\FeeScheduleInterface;
use App\Application\Association\Grants\Contracts\ReceivedGrantsProviderInterface;
use App\Application\Association\Grants\Services\ReceivedGrantsInterface;
use App\Application\Calendar\Services\AddToCalendarLinksFactoryInterface;
use App\Application\Calendar\Services\CalendarAggregatorServiceInterface;
use App\Application\Calendar\Services\CalendarAttendanceSourceRegistryInterface;
use App\Application\Calendar\Services\CalendarFamiliesInterface;
use App\Application\Calendar\Services\CalendarFeedTokenServiceInterface;
use App\Application\Calendar\Services\CalendarSourceRegistryInterface;
use App\Application\Calendar\Services\CalendarSubscriptionLinksFactoryInterface;
use App\Application\Calendar\Services\ICalendarWriterInterface;
use App\Application\Calendar\Services\PersonalCalendarServiceInterface;
use App\Application\Calendar\Services\PublicCalendarFeedDocumentInterface;
use App\Application\Calendar\Services\PublicCalendarFeedInterface;
use App\Application\Content\Services\EditorImageMoverInterface;
use App\Application\Content\Services\EditorImageUploadAuthorizerInterface;
use App\Application\Content\Services\EditorImageUrlsInterface;
use App\Application\Content\Services\EditorTextSourceRegistryInterface;
use App\Application\Content\Services\RichTextSanitizerInterface;
use App\Application\Content\Services\TrixContentMigratorInterface;
use App\Application\Content\Services\TrixHtmlConverterInterface;
use App\Application\Cookies\Services\BrowserStorageRegistryInterface;
use App\Application\Cookies\Services\CookieDeclarationRegistryInterface;
use App\Application\EventParticipants\Services\ErasedEventGuestsInterface;
use App\Application\EventParticipants\Services\EventParticipantsInterface;
use App\Application\EventParticipants\Services\EventParticipantSourceRegistryInterface;
use App\Application\Factories\ResponseDTOFactoryInterface;
use App\Application\Footer\Services\FooterLayoutServiceInterface;
use App\Application\Footer\Services\FooterRendererInterface;
use App\Application\Legal\Services\AppliedPolicyReviewInterface;
use App\Application\Legal\Services\AssembledPolicyInterface;
use App\Application\Legal\Services\KeptPolicyPiecesInterface;
use App\Application\Legal\Services\LegalMailNoticeRegistryInterface;
use App\Application\Legal\Services\LegalMailNoticeServiceInterface;
use App\Application\Legal\Services\LegalPageVersionsInterface;
use App\Application\Legal\Services\LegalTemplatesInterface;
use App\Application\Legal\Services\LegalTextRendererInterface;
use App\Application\Legal\Services\LegalTextStoreInterface;
use App\Application\Legal\Services\LegalVersionRedactionInterface;
use App\Application\Legal\Services\PolicyAssemblyRunnerInterface;
use App\Application\Legal\Services\PolicyPiecesKeeperInterface;
use App\Application\Legal\Services\PolicyPiecesKeepRunnerInterface;
use App\Application\Legal\Services\PrivacyPolicyAssemblerInterface;
use App\Application\Legal\Services\PrivacyPolicyPiecesReaderInterface;
use App\Application\Legal\Services\PrivacyPolicyPiecesRegistryInterface;
use App\Application\Legal\Services\RetentionLabelsInterface;
use App\Application\Legal\Services\SharedPolicyAssemblyInterface;
use App\Application\Legal\Services\SiteLabelsInterface;
use App\Application\Mail\Services\EmailQuotaServiceInterface;
use App\Application\Mail\Services\MailBrandingServiceInterface;
use App\Application\Mail\Services\MailConfigurationServiceInterface;
use App\Application\Mail\Services\MailLogoServiceInterface;
use App\Application\Mail\Services\MailStatisticsServiceInterface;
use App\Application\Mail\Services\MailTestServiceInterface;
use App\Application\Modules\Services\EnabledModulesResolverInterface;
use App\Application\Modules\Services\HostEnvironmentProviderInterface;
use App\Application\Modules\Services\InactiveModulesInterface;
use App\Application\Modules\Services\ModuleCompatibilityChecker;
use App\Application\Modules\Services\ModuleCompatibilityServiceInterface;
use App\Application\Modules\Services\ModuleContextServiceInterface;
use App\Application\Modules\Services\ModuleManagerServiceInterface;
use App\Application\Modules\Services\ModuleMigrationAnalyzerInterface;
use App\Application\Modules\Services\ModuleNavigationRegistryInterface;
use App\Application\Modules\Services\ModulePageRegistryInterface;
use App\Application\Modules\Services\ModulePanelScriptsInterface;
use App\Application\Modules\Services\ModulePermissionRegistryInterface;
use App\Application\Modules\Services\ModuleRouteRegistryInterface;
use App\Application\Modules\Services\ModuleScaffoldingServiceInterface;
use App\Application\Modules\Services\ModuleSlotRegistryInterface;
use App\Application\Modules\Services\SingleProviderRegistryInterface;
use App\Application\Navigation\Services\FooterMenusInterface;
use App\Application\Navigation\Services\MenuItemHrefResolverInterface;
use App\Application\Navigation\Services\MenuServiceInterface;
use App\Application\Navigation\Services\RouteRegistryInterface;
use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Application\Privacy\Services\RetentionPolicySettingsInterface;
use App\Application\QrCodes\Services\QrCodeRendererInterface;
use App\Application\Registration\Services\RegistrationFieldRegistryInterface;
use App\Application\Registration\Services\RegistrationLegalInterface;
use App\Application\Search\Services\SearchSourceRegistryInterface;
use App\Application\Security\Services\ContentSecurityPolicySourcesInterface;
use App\Application\Seo\Services\SeoMetadataFactoryInterface;
use App\Application\Services\AboutPageServiceInterface;
use App\Application\Services\ArticleQueryServiceInterface;
use App\Application\Services\AuthServiceInterface;
use App\Application\Services\ContactServiceInterface;
use App\Application\Services\DashboardWidgetConfigServiceInterface;
use App\Application\Services\EmailVerificationPolicyInterface;
use App\Application\Services\EventQueryServiceInterface;
use App\Application\Services\GalleryQueryServiceInterface;
use App\Application\Services\HeroSlideQueryServiceInterface;
use App\Application\Services\ImageOptimizationServiceInterface;
use App\Application\Services\LegalPageServiceInterface;
use App\Application\Services\LogContextProviderInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Application\Services\SettingsVersionInterface;
use App\Application\Services\SiteBrandingServiceInterface;
use App\Application\Services\SitemapQueryServiceInterface;
use App\Application\Services\SlugRedirectService;
use App\Application\Services\SlugRedirectServiceInterface;
use App\Application\Services\StorageTimezoneConverterInterface;
use App\Application\Services\TagQueryServiceInterface;
use App\Application\Services\ThemeSettingsServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Application\Services\UserModelQueryServiceInterface;
use App\Application\Services\UserServiceInterface;
use App\Application\Services\VerificationLinkLimiterInterface;
use App\Application\Surveys\Contracts\SubjectEndSurveyChoiceInterface;
use App\Application\Surveys\Contracts\SurveySubjectLinksInterface;
use App\Application\Surveys\Services\SurveySubjectSourceRegistryInterface;
use App\Application\TwoFactor\Services\PendingTwoFactorLoginInterface;
use App\Application\Updates\Services\CoreUpdateCheckerInterface;
use App\Application\Updates\Services\CoreVersionServiceInterface;
use App\Application\Updates\Services\GitHubReleaseFetcherInterface;
use App\Application\Updates\Services\ModuleBackupServiceInterface;
use App\Application\Updates\Services\ModuleHealthCheckerInterface;
use App\Application\Updates\Services\ModulePackageInstallerInterface;
use App\Application\Updates\Services\ModulePostUpdateRunnerInterface;
use App\Application\Updates\Services\ModuleUpdateCheckerInterface;
use App\Application\Updates\Services\ModuleUpdaterInterface;
use App\Application\Updates\Services\ReleaseChannelPolicy;
use App\Domain\Mail\Repositories\EmailLogRepositoryInterface;
use App\Domain\Modules\Events\ModuleDisabled;
use App\Domain\Modules\Events\ModuleEnabled;
use App\Domain\Modules\Events\ModuleInstalled;
use App\Domain\Modules\Events\ModuleUninstalled;
use App\Domain\Modules\Events\ModuleUpdated;
use App\Domain\Modules\Repositories\ModuleRepositoryInterface;
use App\Domain\Modules\Services\ConstraintMatcher;
use App\Domain\Modules\ValueObjects\CoreTableRegistry;
use App\Domain\Navigation\Repositories\MenuItemRepositoryInterface;
use App\Domain\Repositories\ArticleRepositoryInterface;
use App\Domain\Repositories\EventRepositoryInterface;
use App\Domain\Repositories\GalleryRepositoryInterface;
use App\Domain\Repositories\PhotoRepositoryInterface;
use App\Domain\Repositories\SlugRedirectRepositoryInterface;
use App\Domain\Repositories\UserRepositoryInterface;
use App\Domain\TwoFactor\TwoFactorChallengeRule;
use App\Domain\Updates\Events\ModuleUpdateCompleted;
use App\Filament\Actions\RowDetailsAction;
use App\Filament\Forms\Components\CleanImageFileUpload;
use App\Filament\Forms\ImageUploads;
use App\Filament\Support\ModalHeadings;
use App\Filament\Support\PanelNavigation;
use App\Filament\Support\PanelSelects;
use App\Filament\Support\PlainLabel;
use App\Filament\Support\SentenceCase;
use App\Filament\Support\UploadedProfilePictures;
use App\Filament\View\ReadableButtonComponent;
use App\Http\Middleware\LimitLivewireRequests;
use App\Http\Middleware\ThrottleWhereListed;
use App\Http\Support\LivewireCaller;
use App\Http\Support\VisitorLine;
use App\Infrastructure\Association\Fees\FeeScheduleReader;
use App\Infrastructure\Association\Grants\ReceivedGrantsReader;
use App\Infrastructure\Auth\UuidEloquentUserProvider;
use App\Infrastructure\Calendar\Export\AddToCalendarLinksFactory;
use App\Infrastructure\Calendar\Export\ICalendarWriter;
use App\Infrastructure\Calendar\Feed\CalendarSubscriptionLinksFactory;
use App\Infrastructure\Calendar\Feed\EloquentCalendarFeedTokenService;
use App\Infrastructure\Calendar\Feed\PublicCalendarFeed;
use App\Infrastructure\Calendar\Feed\PublicCalendarFeedDocument;
use App\Infrastructure\Calendar\Services\CalendarAggregatorService;
use App\Infrastructure\Calendar\Services\CalendarAttendanceSourceRegistry;
use App\Infrastructure\Calendar\Services\CalendarFamilies;
use App\Infrastructure\Calendar\Services\CalendarSourceRegistry;
use App\Infrastructure\Calendar\Services\PersonalCalendarService;
use App\Infrastructure\Content\Services\EditorImageMover;
use App\Infrastructure\Content\Services\EditorImageUrls;
use App\Infrastructure\Content\Services\EditorTextSourceRegistry;
use App\Infrastructure\Content\Services\PanelEditorImageUploadAuthorizer;
use App\Infrastructure\Content\Services\RichTextSanitizer;
use App\Infrastructure\Content\Services\TrixContentMigrator;
use App\Infrastructure\Content\Services\TrixHtmlConverter;
use App\Infrastructure\Content\Sources\AboutHistoryTextSource;
use App\Infrastructure\Content\Sources\ArticleContentTextSource;
use App\Infrastructure\Content\Sources\EventDescriptionTextSource;
use App\Infrastructure\Content\Sources\FooterTextSource;
use App\Infrastructure\Content\Sources\LegalPagesTextSource;
use App\Infrastructure\Content\Sources\LegalPageVersionsTextSource;
use App\Infrastructure\Content\Sources\MailContentTextSource;
use App\Infrastructure\Content\Sources\SiteGuideBodyTextSource;
use App\Infrastructure\Cookies\BrowserStorageRegistry;
use App\Infrastructure\Cookies\CookieDeclarationRegistry;
use App\Infrastructure\Cookies\CoreCookies;
use App\Infrastructure\EventParticipants\EventParticipantSourceRegistry;
use App\Infrastructure\EventParticipants\EventParticipantsReader;
use App\Infrastructure\Factories\EloquentResponseDTOFactory;
use App\Infrastructure\Filament\KeepTablesOnAPageWithRows;
use App\Infrastructure\Footer\FooterRenderer;
use App\Infrastructure\Footer\SettingsFooterLayoutService;
use App\Infrastructure\Knowledge\Persistence\Eloquent\Models\KnowledgeGuideModel;
use App\Infrastructure\Legal\History\LegalPageVersions;
use App\Infrastructure\Legal\History\LegalTextStore;
use App\Infrastructure\Legal\History\LegalVersionRedaction;
use App\Infrastructure\Legal\Kept\KeptPolicyPieces;
use App\Infrastructure\Legal\Kept\PolicyPiecesKeeper;
use App\Infrastructure\Legal\Kept\ProcessPolicyPiecesKeepRunner;
use App\Infrastructure\Legal\LegalMailNoticeRegistry;
use App\Infrastructure\Legal\LegalMailNoticeService;
use App\Infrastructure\Legal\Pieces\PrivacyPolicyPiecesReader;
use App\Infrastructure\Legal\Pieces\PrivacyPolicyPiecesRegistry;
use App\Infrastructure\Legal\Policy\AppliedPolicyReview;
use App\Infrastructure\Legal\Policy\AssembledPolicy;
use App\Infrastructure\Legal\Policy\PrivacyPolicyAssembler;
use App\Infrastructure\Legal\Policy\ProcessPolicyAssemblyRunner;
use App\Infrastructure\Legal\Policy\SharedPolicyAssembly;
use App\Infrastructure\Legal\PublishedLegalPages;
use App\Infrastructure\Legal\RetentionLabels;
use App\Infrastructure\Legal\SiteLabels;
use App\Infrastructure\Legal\Templates\LegalTemplates;
use App\Infrastructure\Mail\Failures\FailedMails;
use App\Infrastructure\Mail\Failures\FailureNotingMailManager;
use App\Infrastructure\Mail\Listeners\CheckQuotaBeforeSending;
use App\Infrastructure\Mail\Listeners\LogSentEmail;
use App\Infrastructure\Mail\Listeners\RecordResendNotice;
use App\Infrastructure\Mail\Listeners\StopMailWhenTurnedOff;
use App\Infrastructure\Mail\Resend\ResendClient;
use App\Infrastructure\Mail\Services\EmailQuotaService;
use App\Infrastructure\Mail\Services\MailBrandingService;
use App\Infrastructure\Mail\Services\MailConfigurationService;
use App\Infrastructure\Mail\Services\MailLogoService;
use App\Infrastructure\Mail\Services\MailStatisticsService;
use App\Infrastructure\Mail\Services\MailTestService;
use App\Infrastructure\Mail\Ses\SnsMessageValidator;
use App\Infrastructure\Mail\Ses\SnsMessageValidatorInterface;
use App\Infrastructure\Modules\Listeners\BuildModuleAssetsOnEnabled;
use App\Infrastructure\Modules\Listeners\ClearCachesOnModuleChange;
use App\Infrastructure\Modules\Listeners\ForgetAssembledPolicyOnModuleChange;
use App\Infrastructure\Modules\Listeners\KeepPolicyPiecesOnModuleChange;
use App\Infrastructure\Modules\Listeners\ReviewAppliedPolicyOnSiteChange;
use App\Infrastructure\Modules\Listeners\SyncPermissionsOnModuleChange;
use App\Infrastructure\Modules\Services\EnabledModulesResolver;
use App\Infrastructure\Modules\Services\HostEnvironmentProvider;
use App\Infrastructure\Modules\Services\ModuleAssetBuilder;
use App\Infrastructure\Modules\Services\ModuleCompatibilityService;
use App\Infrastructure\Modules\Services\ModuleContextService;
use App\Infrastructure\Modules\Services\ModuleDependencyResolver;
use App\Infrastructure\Modules\Services\ModuleDiscoveryService;
use App\Infrastructure\Modules\Services\ModuleManagerService;
use App\Infrastructure\Modules\Services\ModuleManifestReader;
use App\Infrastructure\Modules\Services\ModuleMigrationAnalyzer;
use App\Infrastructure\Modules\Services\ModuleMigrationRunner;
use App\Infrastructure\Modules\Services\ModuleNavigationRegistry;
use App\Infrastructure\Modules\Services\ModulePageRegistry;
use App\Infrastructure\Modules\Services\ModulePanelScripts;
use App\Infrastructure\Modules\Services\ModulePermissionRegistry;
use App\Infrastructure\Modules\Services\ModuleRouteRegistry;
use App\Infrastructure\Modules\Services\ModuleScaffoldingService;
use App\Infrastructure\Modules\Services\ModuleSchemaGuard;
use App\Infrastructure\Modules\Services\ModuleSeederRunner;
use App\Infrastructure\Modules\Services\ModuleSlotRegistry;
use App\Infrastructure\Modules\Services\StubRenderer;
use App\Infrastructure\Modules\SingleProviders\SingleProvider;
use App\Infrastructure\Modules\SingleProviders\SingleProviderRegistry;
use App\Infrastructure\Navigation\Listeners\ActivateMenuItemsOnModuleEnabled;
use App\Infrastructure\Navigation\Listeners\DeactivateMenuItemsOnModuleDisabled;
use App\Infrastructure\Navigation\Listeners\DeleteMenuItemsOnModuleUninstalled;
use App\Infrastructure\Navigation\Persistence\Eloquent\Models\MenuItemModel;
use App\Infrastructure\Navigation\Persistence\Eloquent\Repositories\EloquentMenuItemRepository;
use App\Infrastructure\Navigation\Services\LegalMenuLinks;
use App\Infrastructure\Navigation\Services\MenuItemHrefResolver;
use App\Infrastructure\Navigation\Services\MenuService;
use App\Infrastructure\Navigation\Services\RouteRegistry;
use App\Infrastructure\Navigation\Services\SettingsFooterMenus;
use App\Infrastructure\Persistence\Eloquent\Models\ArticleModel;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\GalleryModel;
use App\Infrastructure\Persistence\Eloquent\Models\HeroSlideModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\SettingModel;
use App\Infrastructure\Persistence\Eloquent\Models\TagModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Persistence\Eloquent\Repositories\EloquentArticleRepository;
use App\Infrastructure\Persistence\Eloquent\Repositories\EloquentEmailLogRepository;
use App\Infrastructure\Persistence\Eloquent\Repositories\EloquentEventRepository;
use App\Infrastructure\Persistence\Eloquent\Repositories\EloquentGalleryRepository;
use App\Infrastructure\Persistence\Eloquent\Repositories\EloquentModuleRepository;
use App\Infrastructure\Persistence\Eloquent\Repositories\EloquentPhotoRepository;
use App\Infrastructure\Persistence\Eloquent\Repositories\EloquentSlugRedirectRepository;
use App\Infrastructure\Persistence\Eloquent\Repositories\EloquentUserRepository;
use App\Infrastructure\Privacy\RetentionPolicy;
use App\Infrastructure\Privacy\RetentionPolicySettings;
use App\Infrastructure\Privacy\RetentionSettingsStore;
use App\Infrastructure\QrCodes\EndroidQrCodeRenderer;
use App\Infrastructure\QrCodes\QrCodeContentPolicy;
use App\Infrastructure\Registration\RegistrationFieldRegistry;
use App\Infrastructure\Registration\RegistrationLegal;
use App\Infrastructure\Search\Services\SearchSourceRegistry;
use App\Infrastructure\Security\ContentSecurityPolicySources;
use App\Infrastructure\Seo\CloudinaryImageUrlBuilder;
use App\Infrastructure\Seo\SeoDescriptionBuilder;
use App\Infrastructure\Seo\SeoMetadataFactory;
use App\Infrastructure\Seo\StructuredDataBuilder;
use App\Infrastructure\Services\AboutPageService;
use App\Infrastructure\Services\ArticleQueryService;
use App\Infrastructure\Services\AuthService;
use App\Infrastructure\Services\ContactService;
use App\Infrastructure\Services\DashboardWidgetConfigService;
use App\Infrastructure\Services\EmailVerificationPolicy;
use App\Infrastructure\Services\EventQueryService;
use App\Infrastructure\Services\GalleryQueryService;
use App\Infrastructure\Services\HeroSlideQueryService;
use App\Infrastructure\Services\ImageOptimizationService;
use App\Infrastructure\Services\LegalPageService;
use App\Infrastructure\Services\Logging\HttpLogContextProvider;
use App\Infrastructure\Services\SettingsCacheVersion;
use App\Infrastructure\Services\SettingsService;
use App\Infrastructure\Services\SiteBrandingService;
use App\Infrastructure\Services\SitemapQueryService;
use App\Infrastructure\Services\TagQueryService;
use App\Infrastructure\Services\ThemeSettingsService;
use App\Infrastructure\Services\TimezoneService;
use App\Infrastructure\Services\UserModelQueryService;
use App\Infrastructure\Services\UserService;
use App\Infrastructure\Services\VerificationLinkLimiter;
use App\Infrastructure\Storage\Cloudinary\CloudinaryPathMapper;
use App\Infrastructure\Storage\Cloudinary\CloudinaryStorageAdapter;
use App\Infrastructure\Support\DailyWarnings;
use App\Infrastructure\Surveys\Services\NullSubjectEndSurveyChoice;
use App\Infrastructure\Surveys\Services\NullSurveySubjectLinks;
use App\Infrastructure\Surveys\Services\SurveySubjectSourceRegistry;
use App\Infrastructure\Time\StorageTimezoneConverter;
use App\Infrastructure\Updates\Services\CoreUpdateChecker;
use App\Infrastructure\Updates\Services\CoreVersionService;
use App\Infrastructure\Updates\Services\GitHubReleaseFetcher;
use App\Infrastructure\Updates\Services\ModuleBackupService;
use App\Infrastructure\Updates\Services\ModuleHealthChecker;
use App\Infrastructure\Updates\Services\ModulePackageInstaller;
use App\Infrastructure\Updates\Services\ModuleUpdateChecker;
use App\Infrastructure\Updates\Services\ModuleUpdater;
use App\Infrastructure\Updates\Services\ProcessModulePostUpdateRunner;
use App\Modules\ModuleLoader;
use App\Policies\ArticlePolicy;
use App\Policies\EventPolicy;
use App\Policies\GalleryPolicy;
use App\Policies\HeroSlidePolicy;
use App\Policies\KnowledgeGuidePolicy;
use App\Policies\MenuItemPolicy;
use App\Policies\RolePolicy;
use App\Policies\TagPolicy;
use App\Policies\UserPolicy;
use Cloudinary\Cloudinary;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\FileUpload;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Navigation\NavigationManager;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Support\Facades\FilamentTimezone;
use Filament\Support\View\Components\ButtonComponent;
use Filament\Tables\Columns\ColorColumn;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Mail\MailManager;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Illuminate\Support\HtmlString;
use Illuminate\Support\ServiceProvider;
use League\Flysystem\Filesystem;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\RequireLivewireHeaders;
use Psr\Log\LoggerInterface;
use Resend\Contracts\Client as ResendClientContract;
use Resend\Laravel\Events\EmailBounced;
use Resend\Laravel\Events\EmailComplained;
use Resend\Laravel\Events\EmailFailed;
use Resend\Laravel\Events\EmailSuppressed;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Image fields name the formats the site can clean, never any image/* (core#968)
        $this->app->bind(FileUpload::class, CleanImageFileUpload::class);
        // Filled buttons whose label reads whatever the site's colour (core#1100)
        $this->app->bind(ButtonComponent::class, ReadableButtonComponent::class);
        // Menu entries whose parent the viewer does not see stand on their own (game-tables#439)
        $this->app->scoped(NavigationManager::class, PanelNavigation::class);

        // Domain Repository bindings
        $this->app->bind(ArticleRepositoryInterface::class, EloquentArticleRepository::class);
        $this->app->bind(EventRepositoryInterface::class, EloquentEventRepository::class);
        $this->app->bind(GalleryRepositoryInterface::class, EloquentGalleryRepository::class);
        $this->app->bind(PhotoRepositoryInterface::class, EloquentPhotoRepository::class);
        $this->app->bind(UserRepositoryInterface::class, EloquentUserRepository::class);
        $this->app->bind(SlugRedirectRepositoryInterface::class, EloquentSlugRedirectRepository::class);

        // Slug redirect system
        $this->app->singleton(SlugRedirectServiceInterface::class, SlugRedirectService::class);

        // Application Service bindings
        $this->app->singleton(SettingsServiceInterface::class, SettingsService::class);
        // The version alone, for long-running processes that keep what they derived from settings (core#825)
        $this->app->singleton(SettingsVersionInterface::class, SettingsService::class);
        $this->app->scoped(SettingsCacheVersion::class);
        $this->app->singleton(
            TimezoneServiceInterface::class,
            fn (): TimezoneService => new TimezoneService((string) config('app.display_timezone')),
        );
        $this->app->bind(StorageTimezoneConverterInterface::class, StorageTimezoneConverter::class);
        $this->app->singleton(LegalMailNoticeRegistryInterface::class, LegalMailNoticeRegistry::class);
        $this->app->singleton(CookieDeclarationRegistryInterface::class, CookieDeclarationRegistry::class);
        // The core's own cookies, declared first like any module's (core#1307)
        $this->callAfterResolving(CookieDeclarationRegistryInterface::class, function (CookieDeclarationRegistryInterface $registry): void {
            $this->app->make(CoreCookies::class)->declareIn($registry);
        });
        $this->app->singleton(BrowserStorageRegistryInterface::class, BrowserStorageRegistry::class);
        $this->app->singleton(ContentSecurityPolicySourcesInterface::class, ContentSecurityPolicySources::class);
        $this->app->singleton(LegalMailNoticeServiceInterface::class, LegalMailNoticeService::class);
        $this->app->singleton(DashboardWidgetConfigServiceInterface::class, DashboardWidgetConfigService::class);
        $this->app->singleton(ThemeSettingsServiceInterface::class, ThemeSettingsService::class);
        $this->app->singleton(ImageOptimizationServiceInterface::class, ImageOptimizationService::class);
        $this->app->singleton(AuthServiceInterface::class, AuthService::class);
        // Fields modules add to the registration form (core#699), registered as they load
        $this->app->singleton(RegistrationFieldRegistryInterface::class, RegistrationFieldRegistry::class);
        // The terms and the privacy notice of that form (core#1308)
        $this->app->bind(RegistrationLegalInterface::class, RegistrationLegal::class);
        $this->app->singleton(EmailVerificationPolicyInterface::class, EmailVerificationPolicy::class);
        $this->app->singleton(VerificationLinkLimiterInterface::class, VerificationLinkLimiter::class);
        $this->app->singleton(UserModelQueryServiceInterface::class, UserModelQueryService::class);
        $this->app->singleton(UserServiceInterface::class, UserService::class);
        $this->app->singleton(LegalPageServiceInterface::class, LegalPageService::class);
        $this->app->singleton(LegalTextRendererInterface::class, static fn ($app) => $app->make(LegalPageServiceInterface::class));
        $this->app->bind(LegalPageVersionsInterface::class, LegalPageVersions::class);
        $this->app->bind(LegalVersionRedactionInterface::class, LegalVersionRedaction::class);
        $this->app->bind(LegalTextStoreInterface::class, LegalTextStore::class);
        $this->app->bind(LegalTemplatesInterface::class, LegalTemplates::class);
        $this->app->bind(AppliedPolicyReviewInterface::class, AppliedPolicyReview::class);
        $this->app->singleton(RetentionLabelsInterface::class, RetentionLabels::class);
        $this->app->singleton(SiteLabelsInterface::class, SiteLabels::class);
        $this->app->singleton(PrivacyPolicyPiecesRegistryInterface::class, PrivacyPolicyPiecesRegistry::class);
        $this->app->scoped(PrivacyPolicyPiecesReaderInterface::class, PrivacyPolicyPiecesReader::class);
        $this->app->scoped(PrivacyPolicyAssemblerInterface::class, PrivacyPolicyAssembler::class);
        // Applied from the panel, put together in a process of its own (core#1286)
        $this->app->bind(PolicyAssemblyRunnerInterface::class, ProcessPolicyAssemblyRunner::class);
        $this->app->bind(SharedPolicyAssemblyInterface::class, SharedPolicyAssembly::class);
        $this->app->bind(AssembledPolicyInterface::class, AssembledPolicy::class);
        // What a module said is kept for when its code is not there to say it (core#1288)
        $this->app->bind(KeptPolicyPiecesInterface::class, KeptPolicyPieces::class);
        $this->app->bind(PolicyPiecesKeeperInterface::class, PolicyPiecesKeeper::class);
        $this->app->bind(PolicyPiecesKeepRunnerInterface::class, ProcessPolicyPiecesKeepRunner::class);
        $this->app->singleton(ContactServiceInterface::class, ContactService::class);

        // Mail system bindings
        $this->app->singleton(MailConfigurationServiceInterface::class, MailConfigurationService::class);
        $this->app->singleton(MailTestServiceInterface::class, MailTestService::class);
        $this->app->scoped(MailBrandingServiceInterface::class, MailBrandingService::class);
        // One request's uploads only
        $this->app->scoped(UploadedProfilePictures::class);
        // bind: CloudinaryImageUrlBuilder reads the config when built
        $this->app->bind(MailLogoServiceInterface::class, MailLogoService::class);
        $this->app->bind(EmailLogRepositoryInterface::class, EloquentEmailLogRepository::class);
        $this->app->singleton(FailedMails::class, fn (): FailedMails => new FailedMails(
            fn (): EmailLogRepositoryInterface => $this->app->make(EmailLogRepositoryInterface::class),
        ));
        // Laravel says when a mail leaves, not when it cannot (core#1130)
        $this->app->extend('mail.manager', fn (): MailManager => new FailureNotingMailManager($this->app));
        $this->app->singleton(ResendClientContract::class, static fn (): ResendClientContract => ResendClient::make());
        $this->app->singleton(EmailQuotaServiceInterface::class, EmailQuotaService::class);
        $this->app->singleton(MailStatisticsServiceInterface::class, MailStatisticsService::class);
        $this->app->singleton(SnsMessageValidatorInterface::class, SnsMessageValidator::class);

        // Log context provider (uses request scoped binding)
        $this->app->bind(LogContextProviderInterface::class, fn ($app) => new HttpLogContextProvider($app['request'] ?? null));

        // Factory bindings
        $this->app->singleton(ResponseDTOFactoryInterface::class, EloquentResponseDTOFactory::class);

        // Query Service bindings (singletons for performance)
        $this->app->singleton(EventQueryServiceInterface::class, EventQueryService::class);
        $this->app->singleton(ArticleQueryServiceInterface::class, ArticleQueryService::class);
        $this->app->singleton(GalleryQueryServiceInterface::class, GalleryQueryService::class);
        $this->app->singleton(HeroSlideQueryServiceInterface::class, HeroSlideQueryService::class);
        $this->app->singleton(SitemapQueryServiceInterface::class, SitemapQueryService::class);
        $this->app->singleton(TagQueryServiceInterface::class, TagQueryService::class);
        $this->app->singleton(AboutPageServiceInterface::class, AboutPageService::class);
        $this->app->singleton(SiteBrandingServiceInterface::class, SiteBrandingService::class);

        // SEO: bind, not singleton — they read config and the current request URL
        $this->app->bind(CloudinaryImageUrlBuilder::class, fn (): CloudinaryImageUrlBuilder => new CloudinaryImageUrlBuilder(
            (string) config('cloudinary.cloud_name', ''),
            (string) config('cloudinary.prefix', ''),
        ));
        $this->app->bind(SeoDescriptionBuilder::class, fn (): SeoDescriptionBuilder => new SeoDescriptionBuilder((string) config('app.display_timezone')));
        $this->app->bind(StructuredDataBuilder::class, fn (): StructuredDataBuilder => new StructuredDataBuilder((string) config('app.display_timezone')));
        $this->app->bind(SeoMetadataFactoryInterface::class, SeoMetadataFactory::class);

        // QR codes for modules: only URLs of this site, plain http only in local and testing
        $this->app->bind(QrCodeRendererInterface::class, fn ($app): QrCodeRendererInterface => new EndroidQrCodeRenderer(
            new QrCodeContentPolicy((string) config('app.url'), $app->environment('local', 'testing')),
        ));

        // Module system bindings
        $this->app->bind(ModuleRepositoryInterface::class, EloquentModuleRepository::class);

        $this->app->singleton(ModuleDiscoveryService::class, fn ($app) => new ModuleDiscoveryService(
            modulesPath: config('modules.path'),
            logger: $app->make(LoggerInterface::class),
        ));

        $this->app->singleton(ModuleAssetBuilder::class, fn ($app) => new ModuleAssetBuilder(
            modulesPath: config('modules.path'),
        ));

        $this->app->singleton(ModuleDependencyResolver::class, fn () => new ModuleDependencyResolver);

        $this->app->singleton(CoreTableRegistry::class);
        $this->app->singleton(ModuleSchemaGuard::class);
        $this->app->bind(ModuleMigrationAnalyzerInterface::class, ModuleMigrationAnalyzer::class);

        $this->app->singleton(ModuleMigrationRunner::class, fn ($app) => new ModuleMigrationRunner(
            modulesPath: config('modules.path'),
            analyzer: $app->make(ModuleMigrationAnalyzerInterface::class),
            schemaGuard: $app->make(ModuleSchemaGuard::class),
        ));

        $this->app->singleton(ModuleSeederRunner::class, fn ($app) => new ModuleSeederRunner(
            modulesPath: config('modules.path'),
            analyzer: $app->make(ModuleMigrationAnalyzerInterface::class),
            loader: $app->make(ModuleLoader::class),
        ));

        $this->app->singleton(ModuleManagerServiceInterface::class, ModuleManagerService::class);

        // Module compatibility gate: resolved while AdminPanelProvider registers, so none of these
        // may depend on services that capture modules.path when they are built
        $this->app->singleton(ConstraintMatcher::class);
        $this->app->singleton(ModuleManifestReader::class, fn ($app): ModuleManifestReader => new ModuleManifestReader($app->make(LoggerInterface::class)));
        $this->app->singleton(ModuleCompatibilityChecker::class);
        $this->app->singleton(HostEnvironmentProviderInterface::class, HostEnvironmentProvider::class);
        $this->app->singleton(ModuleCompatibilityServiceInterface::class, ModuleCompatibilityService::class);
        $this->app->singleton(EnabledModulesResolverInterface::class, EnabledModulesResolver::class);

        // Module SDK services
        $this->app->singleton(StubRenderer::class, fn () => new StubRenderer(base_path('stubs/modules')));

        $this->app->singleton(ModuleScaffoldingServiceInterface::class, fn ($app) => new ModuleScaffoldingService(
            $app->make(StubRenderer::class),
            config('modules.path'),
            $app->make(CoreVersionServiceInterface::class),
            resource_path('js/pages'),
        ));

        $this->app->singleton(ModuleContextServiceInterface::class, ModuleContextService::class);
        $this->app->singleton(ModulePermissionRegistryInterface::class, ModulePermissionRegistry::class);
        $this->app->singleton(ModuleNavigationRegistryInterface::class, ModuleNavigationRegistry::class);
        $this->app->singleton(ModuleSlotRegistryInterface::class, ModuleSlotRegistry::class);
        $this->app->singleton(ModulePageRegistryInterface::class, ModulePageRegistry::class);
        $this->app->singleton(ModuleRouteRegistryInterface::class, ModuleRouteRegistry::class);
        // Module scripts of the admin panel (core#946), filled as each module loads
        $this->app->singleton(ModulePanelScriptsInterface::class, static fn (): ModulePanelScripts => new ModulePanelScripts(
            public_path('build/modules'),
            public_path('hot'),
        ));

        // Calendar system bindings
        $this->app->singleton(CalendarSourceRegistryInterface::class, CalendarSourceRegistry::class);
        $this->app->singleton(CalendarAggregatorServiceInterface::class, CalendarAggregatorService::class);
        // Entries that hang from another one, such as the game sessions of an event (core#1044)
        $this->app->bind(CalendarFamiliesInterface::class, CalendarFamilies::class);
        $this->app->bind(ICalendarWriterInterface::class, ICalendarWriter::class);
        $this->app->bind(AddToCalendarLinksFactoryInterface::class, AddToCalendarLinksFactory::class);
        $this->app->bind(CalendarSubscriptionLinksFactoryInterface::class, CalendarSubscriptionLinksFactory::class);
        $this->app->bind(PublicCalendarFeedInterface::class, PublicCalendarFeed::class);
        $this->app->bind(PublicCalendarFeedDocumentInterface::class, PublicCalendarFeedDocument::class);
        // Personal calendar: modules say what each person attends
        $this->app->singleton(CalendarAttendanceSourceRegistryInterface::class, CalendarAttendanceSourceRegistry::class);
        $this->app->bind(PersonalCalendarServiceInterface::class, PersonalCalendarService::class);
        $this->app->bind(CalendarFeedTokenServiceInterface::class, EloquentCalendarFeedTokenService::class);

        // Who took part in an event: modules say it, the reader joins them (core#1004)
        $this->app->singleton(EventParticipantSourceRegistryInterface::class, EventParticipantSourceRegistry::class);
        $this->app->scoped(EventParticipantsReader::class, static fn ($app): EventParticipantsReader => new EventParticipantsReader(
            $app->make(EventParticipantSourceRegistryInterface::class),
            $app,
            new DailyWarnings(EventParticipantsReader::WARNING_PREFIX, static fn () => Cache::store()),
            $app->make(InactiveModulesInterface::class),
        ));
        $this->app->alias(EventParticipantsReader::class, EventParticipantsInterface::class);
        // Which guests a module erases count already through another registration (core#1281)
        $this->app->alias(EventParticipantsReader::class, ErasedEventGuestsInterface::class);

        // Contracts one module at most may offer, each read through its own reader (core#1018)
        $this->app->singleton(SingleProviderRegistryInterface::class, SingleProviderRegistry::class);
        // The fees in force, from the module that keeps them (core#1018)
        $this->app->scoped(FeeScheduleInterface::class, static fn ($app): FeeScheduleReader => new FeeScheduleReader(new SingleProvider(
            FeeScheduleProviderInterface::class,
            $app->make(SingleProviderRegistryInterface::class),
            $app,
            new DailyWarnings(FeeScheduleReader::WARNING_PREFIX, static fn () => Cache::store()),
            FeeScheduleReader::WARNING_MESSAGE,
        )));
        // The grants received, from the module that keeps them (core#1026)
        $this->app->scoped(ReceivedGrantsInterface::class, static function ($app): ReceivedGrantsReader {
            $warnings = new DailyWarnings(ReceivedGrantsReader::WARNING_PREFIX, static fn () => Cache::store());

            return new ReceivedGrantsReader(
                new SingleProvider(
                    ReceivedGrantsProviderInterface::class,
                    $app->make(SingleProviderRegistryInterface::class),
                    $app,
                    $warnings,
                    ReceivedGrantsReader::WARNING_MESSAGE,
                ),
                $app->make(InactiveModulesInterface::class),
                $warnings,
            );
        });

        // The retention periods of the privacy policy (core#1056): read from the table on every call
        $this->app->scoped(RetentionPolicyInterface::class, static fn ($app): RetentionPolicy => new RetentionPolicy(
            $app->make(RetentionSettingsStore::class),
            new DailyWarnings(RetentionPolicy::WARNING_PREFIX, static fn () => Cache::store()),
        ));
        $this->app->bind(RetentionPolicySettingsInterface::class, RetentionPolicySettings::class);

        // Survey subject sources offered by modules
        $this->app->singleton(SurveySubjectSourceRegistryInterface::class, SurveySubjectSourceRegistry::class);
        // No links from a subject's page until the surveys module binds its own, whichever registers first
        $this->app->singletonIf(SurveySubjectLinksInterface::class, NullSurveySubjectLinks::class);
        // Nor an end survey to choose in a subject's form
        $this->app->singletonIf(SubjectEndSurveyChoiceInterface::class, NullSubjectEndSurveyChoice::class);

        // Extra places the site search looks in (the help centre registers its own)
        $this->app->singleton(SearchSourceRegistryInterface::class, SearchSourceRegistry::class);

        // Navigation system bindings
        $this->app->bind(MenuItemRepositoryInterface::class, EloquentMenuItemRepository::class);
        $this->app->singleton(MenuItemHrefResolverInterface::class, MenuItemHrefResolver::class);
        // Scoped: it remembers each menu for one request or job
        $this->app->scoped(LegalMenuLinks::class);
        $this->app->scoped(PublishedLegalPages::class);
        $this->app->scoped(MenuServiceInterface::class, MenuService::class);
        $this->app->singleton(RouteRegistryInterface::class, RouteRegistry::class);
        $this->app->singleton(FooterMenusInterface::class, SettingsFooterMenus::class);

        // Configurable footer (core#697): the layout in settings and its blocks resolved per request
        $this->app->singleton(FooterLayoutServiceInterface::class, SettingsFooterLayoutService::class);
        $this->app->scoped(FooterRendererInterface::class, FooterRenderer::class);

        // Images inserted with the rich editors: Cloudinary URLs built locally (core#481)
        $this->app->singleton(EditorImageUrlsInterface::class, EditorImageUrls::class);
        $this->app->singleton(RichTextSanitizerInterface::class, RichTextSanitizer::class);
        $this->app->singleton(EditorImageUploadAuthorizerInterface::class, PanelEditorImageUploadAuthorizer::class);
        $this->app->bind(EditorImageMoverInterface::class, EditorImageMover::class);
        // Texts written with a rich editor: the core's come first, the modules add theirs as they load
        $this->app->singleton(EditorTextSourceRegistryInterface::class, static function ($app): EditorTextSourceRegistryInterface {
            $registry = new EditorTextSourceRegistry($app);
            $registry->registerMany([
                EventDescriptionTextSource::class,
                ArticleContentTextSource::class,
                SiteGuideBodyTextSource::class,
                AboutHistoryTextSource::class,
                LegalPagesTextSource::class,
                LegalPageVersionsTextSource::class,
                FooterTextSource::class,
                MailContentTextSource::class,
            ]);

            return $registry;
        });

        // Rich text written with the Trix editor (admin panel before core 3.0)
        $this->app->singleton(TrixHtmlConverterInterface::class, TrixHtmlConverter::class);
        $this->app->singleton(TrixContentMigratorInterface::class, fn ($app) => new TrixContentMigrator(
            $app->make(TrixHtmlConverterInterface::class),
            $app->make(SettingsServiceInterface::class),
            storage_path('app/backups/rich-text'),
        ));

        // Update system bindings
        $this->app->singleton(GitHubReleaseFetcherInterface::class, GitHubReleaseFetcher::class);
        $this->app->singleton(ModuleBackupServiceInterface::class, ModuleBackupService::class);
        $this->app->singleton(ModuleHealthCheckerInterface::class, ModuleHealthChecker::class);
        $this->app->singleton(ReleaseChannelPolicy::class, fn (): ReleaseChannelPolicy => new ReleaseChannelPolicy(
            (bool) config('updates.behavior.allow_prereleases', false),
        ));
        $this->app->singleton(ModuleUpdateCheckerInterface::class, ModuleUpdateChecker::class);
        $this->app->singleton(ModulePackageInstallerInterface::class, ModulePackageInstaller::class);
        $this->app->singleton(ModulePostUpdateRunnerInterface::class, ProcessModulePostUpdateRunner::class);
        $this->app->singleton(ModuleUpdaterInterface::class, ModuleUpdater::class);
        $this->app->singleton(CoreVersionServiceInterface::class, CoreVersionService::class);
        $this->app->singleton(CoreUpdateCheckerInterface::class, CoreUpdateChecker::class);

        // Module loader (for booting enabled modules)
        $this->app->singleton(ModuleLoader::class, fn ($app) => new ModuleLoader(
            $app,
            $app->make(EnabledModulesResolverInterface::class),
        ));

        // Lists never stay on an empty page while others have rows (core#1347). Before any provider
        // boots: Livewire wires its component hooks when it boots
        $this->app->booting(static function (): void {
            Livewire::componentHook(KeepTablesOnAPageWithRows::class);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Register custom UUID-aware user provider to handle old integer-based cookies gracefully
        Auth::provider('uuid-eloquent', fn ($app, array $config) => new UuidEloquentUserProvider($app['hash'], $config['model']));

        // Rate limiter for login: 5 attempts per minute per IP + email combo
        RateLimiter::for(
            'login',
            // The email as the account is found (trimmed, in lower case), so writing it another way
            // does not give the attempts back
            static fn (Request $request) => Limit::perMinute(5)->by(
                (is_string($email = $request->input('email')) ? mb_strtolower(trim($email)) : '').'|'.($request->ip() ?? 'unknown')
            )
        );

        // The site's sign-in challenge (core#770), per pending sign-in and address. The account's
        // own limits, shared with the panel, are TwoFactorChallengeInterface::check()'s
        RateLimiter::for(
            'two-factor-challenge',
            static function (Request $request): Limit {
                $pending = $request->hasSession()
                    ? app(PendingTwoFactorLoginInterface::class)->current($request->session())
                    : null;

                return Limit::perMinute(TwoFactorChallengeRule::ATTEMPTS_PER_MINUTE)
                    ->by('pending:'.($pending->token ?? 'none').'|'.($request->ip() ?? 'unknown'));
            }
        );

        // Livewire requests of whoever cannot open the panel (core#1351), which need no more than its
        // sign-in form. Generous, since several people may be behind one address; the attempts at a
        // password have their own limit. Accounts are counted apart from guests, also by address, so
        // opening many of them gives nobody more
        RateLimiter::for(
            'livewire-outsiders',
            static fn (Request $request): Limit|array => match (LivewireCaller::of($request)) {
                // On its own: within a list Laravel would count everybody together
                LivewireCaller::PanelUser => Limit::none(),
                LivewireCaller::Guest => Limit::perMinute(120)->by('guests:'.VisitorLine::of($request->ip())),
                LivewireCaller::Outsider => [
                    Limit::perMinute(120)->by('account:'.$request->user()?->getAuthIdentifier()),
                    Limit::perMinute(120)->by('accounts:'.VisitorLine::of($request->ip())),
                ],
            }
        );
        Livewire::setUpdateRoute(static fn (array $handle, string $path): Route => RouteFacade::post($path, $handle)
            ->middleware(['web', RequireLivewireHeaders::class, ThrottleWhereListed::class.':livewire-outsiders', LimitLivewireRequests::class]));

        // Rate limiter for contact form: 3 submissions per minute per IP
        RateLimiter::for(
            'contact',
            static fn (Request $request) => Limit::perMinute(3)->by($request->ip() ?? 'unknown')
        );

        // The header panel asks while people type: per account when signed in, so people behind one
        // network address do not share the limit, and per address otherwise
        RateLimiter::for(
            'search-suggestions',
            static fn (Request $request) => Limit::perMinute(60)->by(
                $request->user() !== null
                    ? 'user:'.$request->user()->getAuthIdentifier()
                    : 'ip:'.($request->ip() ?? 'unknown')
            )
        );

        // Public profile cards (core#744), fetched when someone opens one: per account when signed in,
        // so people behind one network address do not share the limit, and per address otherwise.
        // Unknown addresses count alike, so guessing them costs the same
        RateLimiter::for(
            'profile-card',
            static fn (Request $request): Limit => Limit::perMinute(30)->by(
                $request->user() !== null
                    ? 'user:'.$request->user()->getAuthIdentifier()
                    : 'ip:'.($request->ip() ?? 'unknown')
            )
        );

        // Personal calendar feeds: per address, since calendar services fetch everyone's feeds
        // from a few shared network addresses, plus a generous cap per address against guessing
        RateLimiter::for(
            'calendar-feed',
            static fn (Request $request): array => [
                Limit::perMinute(6)->by('token:'.hash('sha256', (string) $request->route('token'))),
                Limit::perMinute(120)->by('ip:'.($request->ip() ?? 'unknown')),
            ]
        );

        // The public calendar feed: per address, generous because calendar services fetch everyone's
        // subscriptions from a few shared network addresses and the document comes from the cache
        RateLimiter::for(
            'calendar-public-feed',
            static fn (Request $request): Limit => Limit::perMinute(60)->by('ip:'.($request->ip() ?? 'unknown'))
        );

        // Mail unsubscribe links: per account, plus a generous cap per address, since mail
        // services post the one-click unsubscribes of many people from a few shared addresses
        RateLimiter::for(
            'mail-unsubscribe',
            static fn (Request $request): array => [
                Limit::perMinute(20)->by('user:'.$request->route('user')),
                Limit::perMinute(120)->by('ip:'.($request->ip() ?? 'unknown')),
            ]
        );

        // Images from the web rich editor: per account, and a cap per hour so a long session cannot
        // fill the image store
        RateLimiter::for(
            'editor-image-upload',
            static fn (Request $request): array => [
                Limit::perMinute(20)->by('user:'.($request->user()?->getAuthIdentifier() ?? $request->ip())),
                Limit::perHour(200)->by('user-hour:'.($request->user()?->getAuthIdentifier() ?? $request->ip())),
            ]
        );

        // Writes of the proposal forms (core#579): per account, with a cap per hour. Each form also
        // stores an image in the image store, so it is kept apart from the plain editor uploads
        RateLimiter::for(
            'proposals',
            static fn (Request $request): array => [
                Limit::perMinute(20)->by('user:'.($request->user()?->getAuthIdentifier() ?? $request->ip())),
                Limit::perHour(120)->by('user-hour:'.($request->user()?->getAuthIdentifier() ?? $request->ip())),
            ]
        );

        // The owner editing their public profile (core#743), per account: saving, the banner (each one a
        // file in the image store) and the availability of an address, asked while typing
        RateLimiter::for(
            'profile-edit',
            static fn (Request $request): array => [
                Limit::perMinute(10)->by('user:'.($request->user()?->getAuthIdentifier() ?? $request->ip())),
                Limit::perHour(60)->by('user-hour:'.($request->user()?->getAuthIdentifier() ?? $request->ip())),
            ]
        );
        // Browser push (core#803): a browser subscribes once per session, and again after a reset
        RateLimiter::for(
            'web-push-subscription',
            static fn (Request $request): array => [
                Limit::perMinute(10)->by('user:'.($request->user()?->getAuthIdentifier() ?? $request->ip())),
                Limit::perHour(60)->by('user-hour:'.($request->user()?->getAuthIdentifier() ?? $request->ip())),
            ]
        );
        // A test notice from the «Avisos» tab (core#804), each one a request to the push service.
        // Shared by this browser's test and the one of each device (core#912); 30 an hour leaves
        // room to try several devices (core#916)
        RateLimiter::for(
            'web-push-test',
            static fn (Request $request): array => [
                Limit::perMinute(3)->by('user:'.($request->user()?->getAuthIdentifier() ?? $request->ip())),
                Limit::perHour(30)->by('user-hour:'.($request->user()?->getAuthIdentifier() ?? $request->ip())),
            ]
        );
        // Two-factor authentication from the account settings (core#769): six attempts a minute per
        // account, since a code is typed on these routes too
        RateLimiter::for(
            'two-factor-manage',
            static fn (Request $request): array => [
                Limit::perMinute(6)->by('user:'.($request->user()?->getAuthIdentifier() ?? $request->ip())),
                Limit::perHour(60)->by('user-hour:'.($request->user()?->getAuthIdentifier() ?? $request->ip())),
            ]
        );
        // What deleting the account would mean (core#1057), asked each time the dialog opens: it runs the
        // whole erasure and rolls it back
        RateLimiter::for(
            'account-deletion-preview',
            static fn (Request $request): array => [
                Limit::perMinute(6)->by('user:'.($request->user()?->getAuthIdentifier() ?? $request->ip())),
                Limit::perHour(30)->by('user-hour:'.($request->user()?->getAuthIdentifier() ?? $request->ip())),
            ]
        );
        RateLimiter::for(
            'profile-banner',
            static fn (Request $request): array => [
                Limit::perMinute(6)->by('user:'.($request->user()?->getAuthIdentifier() ?? $request->ip())),
                Limit::perHour(30)->by('user-hour:'.($request->user()?->getAuthIdentifier() ?? $request->ip())),
            ]
        );
        RateLimiter::for(
            'profile-handle-check',
            static fn (Request $request): array => [
                Limit::perMinute(30)->by('user:'.($request->user()?->getAuthIdentifier() ?? $request->ip())),
                Limit::perHour(300)->by('user-hour:'.($request->user()?->getAuthIdentifier() ?? $request->ip())),
            ]
        );

        Gate::policy(UserModel::class, UserPolicy::class);
        Gate::policy(RoleModel::class, RolePolicy::class);
        Gate::policy(EventModel::class, EventPolicy::class);
        Gate::policy(ArticleModel::class, ArticlePolicy::class);
        Gate::policy(GalleryModel::class, GalleryPolicy::class);
        Gate::policy(HeroSlideModel::class, HeroSlidePolicy::class);
        Gate::policy(TagModel::class, TagPolicy::class);
        Gate::policy(KnowledgeGuideModel::class, KnowledgeGuidePolicy::class);
        Gate::policy(MenuItemModel::class, MenuItemPolicy::class);

        Event::listen(
            ModuleDisabled::class,
            DeactivateMenuItemsOnModuleDisabled::class,
        );
        Event::listen(
            ModuleEnabled::class,
            ActivateMenuItemsOnModuleEnabled::class,
        );

        // Clear Laravel caches when modules change (required for cached routes in production)
        Event::listen(
            ModuleEnabled::class,
            ClearCachesOnModuleChange::class,
        );
        // Build module Vue component assets when enabled (runs async via queue)
        Event::listen(
            ModuleEnabled::class,
            BuildModuleAssetsOnEnabled::class,
        );
        Event::listen(
            ModuleDisabled::class,
            ClearCachesOnModuleChange::class,
        );
        Event::listen(
            ModuleInstalled::class,
            ClearCachesOnModuleChange::class,
        );
        Event::listen(
            ModuleUpdated::class,
            ClearCachesOnModuleChange::class,
        );
        // New permissions of an enabled or updated module reach the role editor right away
        Event::listen(
            ModuleEnabled::class,
            SyncPermissionsOnModuleChange::class,
        );
        Event::listen(
            ModuleUpdated::class,
            SyncPermissionsOnModuleChange::class,
        );
        // What the module says in the privacy policy is kept, for when it is not there to say it (core#1288)
        Event::listen([ModuleEnabled::class, ModuleUpdated::class, ModuleUpdateCompleted::class], KeepPolicyPiecesOnModuleChange::class);
        // And the policy put together a moment ago is not the one that would come out now (core#1286)
        Event::listen([ModuleEnabled::class, ModuleDisabled::class, ModuleUpdated::class, ModuleUninstalled::class, ModuleUpdateCompleted::class], ForgetAssembledPolicyOnModuleChange::class);
        SettingModel::saved(static fn (SettingModel $setting) => resolve(ForgetAssembledPolicyOnModuleChange::class)->settingChanged($setting));
        SettingModel::deleted(static fn (SettingModel $setting) => resolve(ForgetAssembledPolicyOnModuleChange::class)->settingChanged($setting));
        // Nor may the applied one fit the site any more (core#1287)
        Event::listen([ModuleEnabled::class, ModuleDisabled::class, ModuleUpdated::class, ModuleUninstalled::class, ModuleUpdateCompleted::class], ReviewAppliedPolicyOnSiteChange::class);
        SettingModel::saved(static fn (SettingModel $setting) => resolve(ReviewAppliedPolicyOnSiteChange::class)->settingChanged($setting));
        SettingModel::deleted(static fn (SettingModel $setting) => resolve(ReviewAppliedPolicyOnSiteChange::class)->settingChanged($setting));
        Event::listen(
            ModuleUninstalled::class,
            DeleteMenuItemsOnModuleUninstalled::class,
        );

        // Before the quota, whose answer is the last one Laravel asks for
        Event::listen(MessageSending::class, StopMailWhenTurnedOff::class);

        // Email quota enforcement: check quota before sending
        Event::listen(MessageSending::class, CheckQuotaBeforeSending::class);

        // Email logging: log every sent email to the database
        Event::listen(MessageSent::class, LogSentEmail::class);

        // Those that could not be sent, once their job will not try again (core#1130)
        Event::listen(JobProcessing::class, fn (JobProcessing $event) => $this->app->make(FailedMails::class)->jobStarted($event->connectionName, $event->job));
        Event::listen(JobAttempted::class, fn (JobAttempted $event) => $this->app->make(FailedMails::class)->jobEnded($event->job));
        Event::listen(JobTimedOut::class, fn (JobTimedOut $event) => $this->app->make(FailedMails::class)->jobTimedOut($event->job));

        // What Resend tells about a mail later, in the same log (core#1127)
        Event::listen([EmailBounced::class, EmailComplained::class, EmailFailed::class, EmailSuppressed::class], RecordResendNotice::class);

        // Email theme: site name, logo, colors and fonts for every mail view
        View::composer(['mail::*', 'emails.*'], static function (ViewContract $view): void {
            $view->with('mailBranding', app(MailBrandingServiceInterface::class)->branding());
        });

        // Notifications without a salutation of their own sign with the site name, not APP_NAME
        View::composer('notifications::email', static function (ViewContract $view): void {
            if (empty($view->getData()['salutation'] ?? null)) {
                $view->with('salutation', new HtmlString(
                    e(__('Regards,')).'<br>'.e(app(MailBrandingServiceInterface::class)->branding()->siteName),
                ));
            }
        });

        // Calendars start on Monday (European convention)
        DateTimePicker::configureUsing(function (DateTimePicker $component): void {
            $component->firstDayOfWeek(1);
        });

        DatePicker::configureUsing(function (DatePicker $component): void {
            $component->firstDayOfWeek(1);
        });

        $this->preserveFilamentV3Defaults();
        $this->centreIconColumns();
        RowDetailsAction::hideMenusLeftEmpty();
        $this->refuseImagesTheSiteCannotClean();
        PanelSelects::apply();
        $this->showFilamentDatesInDisplayTimezone();
        ModalHeadings::apply();
        $this->keepAcronymsInValidationMessages();

        // Cloudinary driver of the "images" disk (App\Infrastructure\Storage\Cloudinary):
        // URLs built locally, images optimized before upload, missing assets ignored on delete
        Storage::extend('cloudinary', function ($app, $config) {
            $cloudinaryUrl = $config['url'] ?? config('cloudinary.cloud_url');
            $prefix = $config['prefix'] ?? null;

            $cloudinary = new Cloudinary($cloudinaryUrl);
            $imageOptimization = $app->make(ImageOptimizationServiceInterface::class);
            $adapter = new CloudinaryStorageAdapter($cloudinary, new CloudinaryPathMapper($prefix), $imageOptimization, $app->make(HttpFactory::class));

            return new FilesystemAdapter(
                new Filesystem($adapter),
                $adapter,
                $config
            );
        });
    }

    /**
     * Filament 4 changed several defaults; keep the Filament 3 behaviour the admin panel was built on.
     */
    private function preserveFilamentV3Defaults(): void
    {
        // Filters applied on change, not behind an "Apply" button; every page size, including "all".
        // The key sort stays on, as Filament has it: rows that share a value would otherwise be
        // skipped or repeated from one page to the next (core#1282)
        Table::configureUsing(fn (Table $table): Table => $table
            ->deferFilters(false)
            ->paginationPageOptions([5, 10, 25, 50, 'all']));

        // Layout components span the full width of their parent grid
        Section::configureUsing(fn (Section $section): Section => $section->columnSpanFull());
        Grid::configureUsing(fn (Grid $grid): Grid => $grid->columnSpanFull());
        Fieldset::configureUsing(fn (Fieldset $fieldset): Fieldset => $fieldset->columnSpanFull());

        // The "images" disk (Cloudinary) serves public URLs; private visibility would try temporary URLs first
        FileUpload::configureUsing(fn (FileUpload $upload): FileUpload => $upload->visibility('public'));
        ImageColumn::configureUsing(fn (ImageColumn $column): ImageColumn => $column->visibility('public'));
        ImageEntry::configureUsing(fn (ImageEntry $entry): ImageEntry => $entry->visibility('public'));
    }

    /**
     * Image fields, core and modules alike, refuse the formats whose metadata the site cannot remove,
     * HEIC, AVIF, TIFF and BMP among them, whatever list they accept (core#968).
     */
    private function refuseImagesTheSiteCannotClean(): void
    {
        FileUpload::configureUsing(fn (FileUpload $upload): FileUpload => ImageUploads::guard($upload));
    }

    /**
     * Icons and colour swatches sit in the middle of their column, under its heading (core#399).
     * Every table of the core and the modules gets it; a column can still align itself otherwise.
     */
    private function centreIconColumns(): void
    {
        IconColumn::configureUsing(fn (IconColumn $column): IconColumn => $column->alignCenter());
        ColorColumn::configureUsing(fn (ColorColumn $column): ColorColumn => $column->alignCenter());
    }

    /**
     * Filament reads and shows dates in the display zone, whatever zone they are stored in.
     */
    private function showFilamentDatesInDisplayTimezone(): void
    {
        $zone = (string) config('app.display_timezone');

        // Pickers only; columns and entries keep the storage zone unless told otherwise
        FilamentTimezone::set($zone);
        TextColumn::configureUsing(fn (TextColumn $column): TextColumn => $column->timezone($zone));
        TextEntry::configureUsing(fn (TextEntry $entry): TextEntry => $entry->timezone($zone));
    }

    /**
     * Validation messages name a field by its label in lower case («El campo título es obligatorio»).
     * Filament lowers the first letter whatever follows, so «URL externa» became «uRL externa»: every
     * field of the core and the modules lowers it only when the label does not open with an acronym
     * (core#1034). A field that names its own validation attribute keeps it.
     */
    private function keepAcronymsInValidationMessages(): void
    {
        Field::configureUsing(fn (Field $field): Field => $field->validationAttribute(
            function (Field $component): ?string {
                $label = PlainLabel::of($component->getLabel());

                return $label === '' ? null : SentenceCase::lowerFirst($label);
            },
        ));
    }
}
