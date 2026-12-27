<?php

declare(strict_types=1);

namespace App\Modules;

use App\Application\Activity\Services\ActivitySourceRegistryInterface;
use App\Application\Analytics\Services\PublicMiddlewareRegistryInterface;
use App\Application\Analytics\Services\UsageEventCatalogInterface;
use App\Application\Analytics\Services\UsageFilterRegistryInterface;
use App\Application\AnnouncedContent\Services\AnnouncedContentSourceRegistryInterface;
use App\Application\Association\Fees\Contracts\FeeScheduleProviderInterface;
use App\Application\Association\Grants\Contracts\ReceivedGrantsProviderInterface;
use App\Application\Authorization\Contracts\AssociationMemberCountProviderInterface;
use App\Application\Authorization\Contracts\AssociationMemberHistoryProviderInterface;
use App\Application\Authorization\DTOs\PermissionDefinitionDTO;
use App\Application\Authorization\Services\PermissionRegistryInterface;
use App\Application\Bots\Services\BotRegistryInterface;
use App\Application\Calendar\Services\CalendarAttendanceSourceRegistryInterface;
use App\Application\Calendar\Services\CalendarSourceRegistryInterface;
use App\Application\Content\Services\EditorTextSourceRegistryInterface;
use App\Application\EventParticipants\Services\EventParticipantSourceRegistryInterface;
use App\Application\Knowledge\Services\KnowledgeCapabilityRegistryInterface;
use App\Application\Legal\Services\PrivacyPolicyPiecesRegistryInterface;
use App\Application\Linking\Services\LinkableRecordSourceRegistryInterface;
use App\Application\Mail\Content\Services\EditableMailRegistryInterface;
use App\Application\Mail\Services\MailCategoryRegistryInterface;
use App\Application\Mail\Services\MailSubjectTitleSourceRegistryInterface;
use App\Application\Media\Services\MediaSourceRegistryInterface;
use App\Application\Messaging\Services\ConversationContextRegistryInterface;
use App\Application\Messaging\Services\ConversationPartyRegistryInterface;
use App\Application\Modules\DTOs\PagePrefixDTO;
use App\Application\Modules\DTOs\PermissionDTO;
use App\Application\Modules\Services\EnabledModulesResolverInterface;
use App\Application\Modules\Services\ModuleCompatibilityServiceInterface;
use App\Application\Modules\Services\ModuleNavigationRegistryInterface;
use App\Application\Modules\Services\ModulePageRegistryInterface;
use App\Application\Modules\Services\ModulePanelScriptsInterface;
use App\Application\Modules\Services\ModuleRouteRegistryInterface;
use App\Application\Modules\Services\ModuleSlotRegistryInterface;
use App\Application\Modules\Services\SingleProviderRegistryInterface;
use App\Application\Payments\Services\PaymentSourceRegistryInterface;
use App\Application\PeriodActivities\Services\PeriodActivitySourceRegistryInterface;
use App\Application\PeriodSources\Services\PeriodSourceRegistryInterface;
use App\Application\PeriodTotals\Services\PeriodTotalsSourceRegistryInterface;
use App\Application\PersonalData\Services\PersonalDataSourceRegistryInterface;
use App\Application\Profiles\Services\ProfileBadgeSourceRegistryInterface;
use App\Application\Profiles\Services\ProfileSectionRegistryInterface;
use App\Application\Profiles\Services\ProfileStatRegistryInterface;
use App\Application\Proposals\Services\EventProposalRequestRegistryInterface;
use App\Application\Publications\Services\PublicationSourceRegistryInterface;
use App\Application\Realtime\Services\RealtimeChannelRegistryInterface;
use App\Application\Registration\Services\RegistrationFieldRegistryInterface;
use App\Application\Search\Services\SearchSourceRegistryInterface;
use App\Application\SiteBlocks\Services\SiteBlockRegistryInterface;
use App\Application\SiteNotifications\Services\NamedPeopleSourceRegistryInterface;
use App\Application\Surveys\Services\SurveySubjectSourceRegistryInterface;
use App\Domain\Modules\Entities\Module;
use App\Domain\Modules\Exceptions\ModuleNotFoundException;
use App\Domain\Modules\ValueObjects\ModuleSetFingerprint;
use App\Infrastructure\Modules\Services\ModulePathResolver;
use App\Infrastructure\Modules\SingleProviders\UnreadableProviderHook;
use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Log;
use Throwable;

final class ModuleLoader
{
    /** @var array<string, ModuleServiceProvider> */
    private array $loadedProviders = [];

    /** The modules this process booted with, whether or not each one booted; null until boot() runs */
    private ?ModuleSetFingerprint $bootedWith = null;

    public function __construct(
        private readonly Application $app,
        private readonly EnabledModulesResolverInterface $resolver,
        private readonly ModulePathResolver $paths = new ModulePathResolver,
    ) {}

    /**
     * Boot all enabled modules.
     */
    public function boot(): void
    {
        $modules = $this->getEnabledModules();
        $this->bootedWith = ModuleSetFingerprint::of($modules);

        foreach ($modules as $module) {
            try {
                $this->bootModule($module);
            } catch (Throwable $e) {
                Log::error('[ModuleLoader] Failed to boot module', [
                    'module' => $module->name()->value,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Boot a specific module, once: a module booted already (e.g. to run its seeders while
     * it was being enabled) keeps its provider and hooks.
     */
    public function bootModule(Module $module): void
    {
        if ($this->isLoaded($module->name()->value)) {
            return;
        }

        try {
            $modulePath = $this->paths->resolve($module);
        } catch (ModuleNotFoundException) {
            // Unreachable for an approved module: without module.json in the modules
            // directory the compatibility check rejects it (shown on the panel banner)
            return;
        }

        $provider = $this->buildProvider($module, $modulePath);

        if (! $provider instanceof ModuleServiceProvider) {
            return;
        }

        // Before anything else of the module runs (core#1018): if booting it fails further on,
        // the contracts it offers stay registered, so their readers see a broken provider and
        // fail closed instead of taking the site for one without the module
        $this->registerProviderSingleProviders($provider, $module->name()->value);
        // The same for what a report asks it about a period, its activities (core#1021) and its
        // totals (core#1333): a report never takes a broken module for one with nothing to tell
        $this->registerProviderPeriodSources(PeriodActivitySourceRegistryInterface::class, $provider->registerPeriodActivitySources(...), $module->name()->value);
        $this->registerProviderPeriodSources(PeriodTotalsSourceRegistryInterface::class, $provider->registerPeriodTotalsSources(...), $module->name()->value);
        // The same for who took part in an event through it (core#1202): never a list without them
        $this->registerProviderEventParticipantSources($provider, $module->name()->value);
        // The same for what it announced (core#1169): an announcement waits for a broken module
        $this->registerProviderAnnouncedContentSources($provider, $module->name()->value);
        // The same for what the things it tells about are called (core#1229): never an old title instead
        $this->registerProviderMailSubjectTitleSources($provider, $module->name()->value);
        // The same for who the people its notices name still are (core#1216): a broken module is told of
        $this->registerProviderNamedPeopleSources($provider, $module->name()->value);
        // The same for what it keeps about people (core#1055): never forgotten because it broke later
        $undeclared = $this->registerProviderPersonalDataSources($provider, $module->name()->value);
        // And what it says about it in the privacy policy (core#1278): never a policy that forgets a broken module
        $piecesUndeclared = $this->registerProviderPrivacyPolicyPieces($provider, $module->name()->value);

        $this->registerTranslationNamespace($provider->moduleName(), $modulePath.'/lang');

        $this->app->register($provider);
        $this->loadedProviders[$module->name()->value] = $provider;

        // Only now: a module that broke above is broken, not running without saying what it keeps
        if ($undeclared) {
            $this->app->make(PersonalDataSourceRegistryInterface::class)->markUndeclared($module->name()->value);
        }

        if ($piecesUndeclared && $this->app->bound(PrivacyPolicyPiecesRegistryInterface::class)) {
            $this->app->make(PrivacyPolicyPiecesRegistryInterface::class)->markUndeclared($module->name()->value);
        }

        // Register slots from the provider
        $this->registerProviderSlots($provider);

        // Register permissions from the provider
        $this->registerProviderPermissions($provider);

        // Register page prefixes from the provider
        $this->registerProviderPagePrefixes($provider);

        // Register routes from the provider
        $this->registerProviderRoutes($provider);

        // Register calendar sources from the provider
        $this->registerProviderCalendarSources($provider, $module->name()->value);

        // Register calendar attendance sources from the provider
        $this->registerProviderCalendarAttendanceSources($provider, $module->name()->value);

        // Register indexed search sources from the provider
        $this->registerProviderSearchSources($provider, $module->name()->value);

        // Register media usage sources from the provider
        $this->registerProviderMediaSources($provider, $module->name()->value);

        // Register editor text sources from the provider
        $this->registerProviderEditorTextSources($provider, $module->name()->value);

        // Register private real-time channels from the provider
        $this->registerProviderRealtimeChannels($provider, $module->name()->value);

        // Register site blocks from the provider
        $this->registerProviderSiteBlocks($provider, $module->name()->value);

        // Register bots from the provider
        $this->registerProviderBots($provider, $module->name()->value);

        // Register conversation contexts and parties from the provider (core#905)
        $this->registerProviderConversationContributions($provider, $module->name()->value);

        // Register public profile sections and stats from the provider
        $this->registerProviderProfileSections($provider, $module->name()->value);
        $this->registerProviderProfileStats($provider, $module->name()->value);
        $this->registerProviderProfileBadgeSources($provider, $module->name()->value);

        // Register survey subject sources from the provider
        $this->registerProviderSurveySubjectSources($provider, $module->name()->value);

        // Register activity sources from the provider
        $this->registerProviderActivitySources($provider, $module->name()->value);

        // Register payment sources from the provider
        $this->registerProviderPaymentSources($provider, $module->name()->value);
        $this->registerProviderUsageFilters($provider, $module->name()->value);

        // Register publication sources from the provider
        $this->registerProviderPublicationSources($provider, $module->name()->value);

        // Register linkable record sources from the provider
        $this->registerProviderLinkableRecordSources($provider, $module->name()->value);

        // Register event proposal requests from the provider
        $this->registerProviderEventProposalRequests($provider, $module->name()->value);

        // Register registration form fields from the provider
        $this->registerProviderRegistrationFields($provider, $module->name()->value);

        // Register knowledge capabilities from the provider
        $this->registerProviderKnowledgeCapabilities($provider, $module->name()->value);

        // Register mail categories from the provider
        $this->registerProviderMailCategories($provider, $module->name()->value);

        // Register the mails whose content the association may change (core#1005)
        $this->registerProviderEditableMails($provider, $module->name()->value);

        // Register the scripts the module loads in the admin panel (core#946)
        $this->registerProviderPanelScripts($provider, $module->name()->value);

        // Register the usage events the module sends (core#943)
        $this->registerProviderUsageEvents($provider, $module->name()->value);

        // Register the middleware the module declares as never refusing guests (core#998)
        $this->registerProviderPublicMiddleware($provider, $module->name()->value, $module->namespace());

        // Register navigation from the provider
        $this->registerProviderNavigation($provider);
    }

    /**
     * The module's hooks (permissions, navigation…) translate their labels as soon as they are
     * read. While the application boots, a provider registered from another provider's boot()
     * is only booted after that one finishes, so the module's own loadTranslations() has not
     * run yet; a key asked before its namespace exists is cached as an empty group and stays
     * untranslated for the whole request. Registering the namespace here, before the hooks,
     * avoids it (core#429).
     */
    private function registerTranslationNamespace(string $namespace, string $langPath): void
    {
        if (is_dir($langPath)) {
            $this->app->make('translator')->addNamespace($namespace, $langPath);
        }
    }

    /**
     * Register slots from a module provider.
     */
    private function registerProviderSlots(ModuleServiceProvider $provider): void
    {
        $slots = $provider->registerSlots();

        if ($slots === []) {
            return;
        }

        if ($this->app->bound(ModuleSlotRegistryInterface::class)) {
            $slotRegistry = $this->app->make(ModuleSlotRegistryInterface::class);
            $slotRegistry->registerMany($slots);
        }
    }

    /**
     * Register permissions from a module provider.
     */
    private function registerProviderPermissions(ModuleServiceProvider $provider): void
    {
        $permissions = $provider->registerPermissions();

        if ($permissions === []) {
            return;
        }

        if (! $this->app->bound(PermissionRegistryInterface::class)) {
            return;
        }

        /** @var PermissionRegistryInterface $permissionRegistry */
        $permissionRegistry = $this->app->make(PermissionRegistryInterface::class);

        // Convert module PermissionDTO to PermissionDefinitionDTO
        $definitions = array_map(
            $this->convertPermissionDTO(...),
            $permissions
        );

        $permissionRegistry->registerMany($definitions);
    }

    /**
     * Register page prefixes from a module provider.
     */
    private function registerProviderPagePrefixes(ModuleServiceProvider $provider): void
    {
        $prefixes = $provider->registerPagePrefixes();

        if ($prefixes === []) {
            return;
        }

        if ($this->app->bound(ModulePageRegistryInterface::class)) {
            $pageRegistry = $this->app->make(ModulePageRegistryInterface::class);
            $pageRegistry->registerMany($prefixes);
        }
    }

    /**
     * Register routes from a module provider.
     */
    private function registerProviderRoutes(ModuleServiceProvider $provider): void
    {
        $routes = $provider->registerRoutes();

        if ($routes === []) {
            return;
        }

        if ($this->app->bound(ModuleRouteRegistryInterface::class)) {
            $routeRegistry = $this->app->make(ModuleRouteRegistryInterface::class);
            $routeRegistry->registerMany($routes);
        }
    }

    /**
     * Register calendar sources from a module provider.
     */
    private function registerProviderCalendarSources(ModuleServiceProvider $provider, string $moduleName): void
    {
        $sources = $provider->registerCalendarSources();

        if ($sources === []) {
            return;
        }

        if ($this->app->bound(CalendarSourceRegistryInterface::class)) {
            $sourceRegistry = $this->app->make(CalendarSourceRegistryInterface::class);
            $sourceRegistry->registerMany($sources, $moduleName);
        }
    }

    /**
     * Register calendar attendance sources from a module provider.
     */
    private function registerProviderCalendarAttendanceSources(ModuleServiceProvider $provider, string $moduleName): void
    {
        $sources = $provider->registerCalendarAttendanceSources();

        if ($sources === []) {
            return;
        }

        if ($this->app->bound(CalendarAttendanceSourceRegistryInterface::class)) {
            $this->app->make(CalendarAttendanceSourceRegistryInterface::class)->registerMany($sources, $moduleName);
        }
    }

    /**
     * Register event participant sources from a module provider, or that it offers none, so one
     * that breaks later is not taken for one whose people are missing (core#1202).
     */
    private function registerProviderEventParticipantSources(ModuleServiceProvider $provider, string $moduleName): void
    {
        if (! $this->app->bound(EventParticipantSourceRegistryInterface::class)) {
            return;
        }

        $registry = $this->app->make(EventParticipantSourceRegistryInterface::class);

        try {
            $sources = $provider->registerEventParticipantSources();

            if ($sources === []) {
                $registry->markWithoutSources($moduleName);
            } else {
                $registry->registerMany($sources, $moduleName);
            }
        } catch (Throwable) {
            // Warned by the reader, once a day; the module goes on without its sources
            $registry->markUnreadable($moduleName);
        }
    }

    /**
     * Register the sources a hook of a module provider gives for one of the period contracts
     * (core#1021, core#1333).
     *
     * @param  class-string<PeriodSourceRegistryInterface>  $registryClass
     * @param  Closure(): array<class-string>  $hook
     */
    private function registerProviderPeriodSources(string $registryClass, Closure $hook, string $moduleName): void
    {
        if (! $this->app->bound($registryClass)) {
            return;
        }

        $registry = $this->app->make($registryClass);

        try {
            $registry->registerMany($hook(), $moduleName);
        } catch (Throwable) {
            // Warned by the reader, once a day; the module goes on without its sources
            $registry->markUnreadable($moduleName);
        }
    }

    /**
     * Register announced content sources from a module provider (core#1169).
     */
    private function registerProviderAnnouncedContentSources(ModuleServiceProvider $provider, string $moduleName): void
    {
        if (! $this->app->bound(AnnouncedContentSourceRegistryInterface::class)) {
            return;
        }

        $registry = $this->app->make(AnnouncedContentSourceRegistryInterface::class);

        try {
            $registry->registerMany($provider->registerAnnouncedContentSources(), $moduleName);
        } catch (Throwable) {
            // Warned by the reader, once a day; the module goes on without its sources
            $registry->markUnreadable($moduleName);
        }
    }

    /**
     * Register the sources of titles of muted things from a module provider (core#1229).
     */
    private function registerProviderMailSubjectTitleSources(ModuleServiceProvider $provider, string $moduleName): void
    {
        if (! $this->app->bound(MailSubjectTitleSourceRegistryInterface::class)) {
            return;
        }

        $registry = $this->app->make(MailSubjectTitleSourceRegistryInterface::class);

        try {
            $registry->registerMany($provider->registerMailSubjectTitleSources(), $moduleName);
        } catch (Throwable) {
            // Warned when a title is asked for, once a day; the module goes on without its sources
            $registry->markUnreadable($moduleName);
        }
    }

    /**
     * Register the sources of the people named by notices from a module provider (core#1216).
     */
    private function registerProviderNamedPeopleSources(ModuleServiceProvider $provider, string $moduleName): void
    {
        if (! $this->app->bound(NamedPeopleSourceRegistryInterface::class)) {
            return;
        }

        $registry = $this->app->make(NamedPeopleSourceRegistryInterface::class);

        try {
            $registry->registerMany($provider->registerNamedPeopleSources(), $moduleName);
        } catch (Throwable) {
            // Warned when somebody of the module is asked for, once a day; the module goes on without it
            $registry->markUnreadable($moduleName);
        }
    }

    /**
     * Register the contracts one module at most may offer (core#1018). Each hook returns a class
     * or null; a new contract of this kind adds its line here, with its interface and its hook.
     *
     * Each hook is read on its own (core#1017), so one that throws never costs the module its other
     * contracts. A hook that throws registers UnreadableProviderHook: the contract stays offered
     * but cannot be built, so its reader warns and fails closed instead of taking the site for one
     * without the module.
     */
    private function registerProviderSingleProviders(ModuleServiceProvider $provider, string $moduleName): void
    {
        if (! $this->app->bound(SingleProviderRegistryInterface::class)) {
            return;
        }

        $registry = $this->app->make(SingleProviderRegistryInterface::class);

        /** @var array<class-string, Closure(): ?string> $hooks */
        $hooks = [
            FeeScheduleProviderInterface::class => $provider->registerFeeScheduleProvider(...),
            ReceivedGrantsProviderInterface::class => $provider->registerReceivedGrantsProvider(...),
            AssociationMemberCountProviderInterface::class => $provider->registerAssociationMemberCountProvider(...),
            AssociationMemberHistoryProviderInterface::class => $provider->registerAssociationMemberHistoryProvider(...),
        ];

        foreach ($hooks as $contract => $hook) {
            try {
                $providerClass = $hook();
            } catch (Throwable) {
                // Warned by the contract's reader, once a day, when it tries to build the provider
                $providerClass = UnreadableProviderHook::class;
            }

            if ($providerClass !== null) {
                $registry->register($contract, $providerClass, $moduleName);
            }
        }
    }

    /**
     * Register indexed search sources from a module provider.
     */
    private function registerProviderSearchSources(ModuleServiceProvider $provider, string $moduleName): void
    {
        $sources = $provider->registerSearchSources();

        if ($sources === []) {
            return;
        }

        if ($this->app->bound(SearchSourceRegistryInterface::class)) {
            $this->app->make(SearchSourceRegistryInterface::class)->registerMany($sources, $moduleName);
        }
    }

    /**
     * Register media usage sources from a module provider.
     */
    private function registerProviderMediaSources(ModuleServiceProvider $provider, string $moduleName): void
    {
        $sources = $provider->registerMediaSources();

        if ($sources === []) {
            return;
        }

        if ($this->app->bound(MediaSourceRegistryInterface::class)) {
            $this->app->make(MediaSourceRegistryInterface::class)->registerMany($sources, $moduleName);
        }
    }

    /**
     * Register editor text sources from a module provider.
     */
    private function registerProviderEditorTextSources(ModuleServiceProvider $provider, string $moduleName): void
    {
        $sources = $provider->registerEditorTextSources();

        if ($sources === []) {
            return;
        }

        if ($this->app->bound(EditorTextSourceRegistryInterface::class)) {
            $this->app->make(EditorTextSourceRegistryInterface::class)->registerMany($sources, $moduleName);
        }
    }

    /**
     * Register private real-time channels from a module provider.
     */
    private function registerProviderRealtimeChannels(ModuleServiceProvider $provider, string $moduleName): void
    {
        $channels = $provider->registerRealtimeChannels();

        if ($channels === []) {
            return;
        }

        if ($this->app->bound(RealtimeChannelRegistryInterface::class)) {
            $this->app->make(RealtimeChannelRegistryInterface::class)->registerMany($channels, $moduleName);
        }
    }

    /**
     * Register site blocks (footer, popups) from a module provider.
     */
    private function registerProviderSiteBlocks(ModuleServiceProvider $provider, string $moduleName): void
    {
        $blocks = $provider->registerSiteBlocks();

        if ($blocks === []) {
            return;
        }

        if ($this->app->bound(SiteBlockRegistryInterface::class)) {
            $this->app->make(SiteBlockRegistryInterface::class)->registerMany($blocks, $moduleName);
        }
    }

    /**
     * Register the scripts a module loads in the admin panel (core#946).
     */
    private function registerProviderPanelScripts(ModuleServiceProvider $provider, string $moduleName): void
    {
        $scripts = $provider->registerPanelScripts();

        if ($scripts === []) {
            return;
        }

        if ($this->app->bound(ModulePanelScriptsInterface::class)) {
            $this->app->make(ModulePanelScriptsInterface::class)->register($moduleName, $scripts);
        }
    }

    /**
     * Register bots (accounts that are not people) from a module provider.
     */
    private function registerProviderBots(ModuleServiceProvider $provider, string $moduleName): void
    {
        $bots = $provider->registerBots();

        if ($bots === []) {
            return;
        }

        if ($this->app->bound(BotRegistryInterface::class)) {
            $this->app->make(BotRegistryInterface::class)->registerMany($bots, $moduleName);
        }
    }

    /**
     * Register conversation contexts and parties (core#905) from a module provider.
     */
    private function registerProviderConversationContributions(ModuleServiceProvider $provider, string $moduleName): void
    {
        $contexts = $provider->registerConversationContexts();
        if ($contexts !== [] && $this->app->bound(ConversationContextRegistryInterface::class)) {
            $this->app->make(ConversationContextRegistryInterface::class)->registerMany($contexts, $moduleName);
        }

        $parties = $provider->registerConversationParties();
        if ($parties !== [] && $this->app->bound(ConversationPartyRegistryInterface::class)) {
            $this->app->make(ConversationPartyRegistryInterface::class)->registerMany($parties, $moduleName);
        }
    }

    /**
     * Register public profile sections from a module provider.
     */
    private function registerProviderProfileSections(ModuleServiceProvider $provider, string $moduleName): void
    {
        $sections = $provider->registerProfileSections();

        if ($sections === []) {
            return;
        }

        if ($this->app->bound(ProfileSectionRegistryInterface::class)) {
            $this->app->make(ProfileSectionRegistryInterface::class)->registerMany($sections, $moduleName);
        }
    }

    /**
     * Register public profile stats from a module provider.
     */
    private function registerProviderProfileStats(ModuleServiceProvider $provider, string $moduleName): void
    {
        $stats = $provider->registerProfileStats();

        if ($stats === []) {
            return;
        }

        if ($this->app->bound(ProfileStatRegistryInterface::class)) {
            $this->app->make(ProfileStatRegistryInterface::class)->registerMany($stats, $moduleName);
        }
    }

    /**
     * Register the featured badge sources of public profiles from a module provider.
     */
    private function registerProviderProfileBadgeSources(ModuleServiceProvider $provider, string $moduleName): void
    {
        $sources = $provider->registerProfileBadgeSources();

        if ($sources === []) {
            return;
        }

        if ($this->app->bound(ProfileBadgeSourceRegistryInterface::class)) {
            $this->app->make(ProfileBadgeSourceRegistryInterface::class)->registerMany($sources, $moduleName);
        }
    }

    /**
     * Register survey subject sources from a module provider.
     */
    private function registerProviderSurveySubjectSources(ModuleServiceProvider $provider, string $moduleName): void
    {
        $sources = $provider->registerSurveySubjectSources();

        if ($sources === []) {
            return;
        }

        if ($this->app->bound(SurveySubjectSourceRegistryInterface::class)) {
            $sourceRegistry = $this->app->make(SurveySubjectSourceRegistryInterface::class);
            $sourceRegistry->registerMany($sources, $moduleName);
        }
    }

    /**
     * Register personal data sources from a module provider (core#1055). Answers whether it offers
     * none and does not say it keeps nothing about people (core#1083).
     */
    private function registerProviderPersonalDataSources(ModuleServiceProvider $provider, string $moduleName): bool
    {
        if (! $this->app->bound(PersonalDataSourceRegistryInterface::class)) {
            return false;
        }

        $registry = $this->app->make(PersonalDataSourceRegistryInterface::class);

        try {
            $sources = $provider->registerPersonalDataSources();
            $registry->registerMany($sources, $moduleName);
            $keepsNone = $provider->keepsNoPersonalData();

            if ($sources !== [] && $keepsNone) {
                $registry->markUnreadable($moduleName, 'contradiction');
            }

            return $sources === [] && ! $keepsNone;
        } catch (Throwable) {
            // Warned by the registry; the module goes on, and every export and erasure fails
            $registry->markUnreadable($moduleName);

            return false;
        }
    }

    /**
     * Register privacy policy pieces from a module provider (core#1278). Answers whether it offers none
     * and does not say it keeps nothing about people.
     */
    private function registerProviderPrivacyPolicyPieces(ModuleServiceProvider $provider, string $moduleName): bool
    {
        if (! $this->app->bound(PrivacyPolicyPiecesRegistryInterface::class)) {
            return false;
        }

        $registry = $this->app->make(PrivacyPolicyPiecesRegistryInterface::class);

        try {
            $pieces = $provider->registerPrivacyPolicyPieces();
            $registry->registerMany($pieces, $moduleName);
            $keepsNone = $provider->keepsNoPersonalData();

            if ($pieces !== [] && $keepsNone) {
                $registry->markUnreadable($moduleName, 'contradiction');
            } elseif ($keepsNone && $provider->registerPersonalDataSources() !== []) {
                // Its sources say it does keep something: silent, the policy would look complete without it (core#1322)
                $registry->markUnreadable($moduleName, 'sources_contradiction');
            }

            return $pieces === [] && ! $keepsNone;
        } catch (Throwable) {
            $registry->markUnreadable($moduleName);

            return false;
        }
    }

    /**
     * Register activity sources from a module provider.
     */
    private function registerProviderActivitySources(ModuleServiceProvider $provider, string $moduleName): void
    {
        $sources = $provider->registerActivitySources();

        if ($sources === []) {
            return;
        }

        if ($this->app->bound(ActivitySourceRegistryInterface::class)) {
            $this->app->make(ActivitySourceRegistryInterface::class)->registerMany($sources, $moduleName);
        }
    }

    /**
     * Register payment sources from a module provider (core#1024).
     */
    private function registerProviderPaymentSources(ModuleServiceProvider $provider, string $moduleName): void
    {
        $sources = $provider->registerPaymentSources();

        if ($sources === []) {
            return;
        }

        if ($this->app->bound(PaymentSourceRegistryInterface::class)) {
            $this->app->make(PaymentSourceRegistryInterface::class)->registerMany($sources, $moduleName);
        }
    }

    /**
     * Register the filters of the module's pages for usage analytics (core#944). A declaration that
     * cannot be built never stops the module from loading: its filters are left out and one
     * warning names the module.
     */
    private function registerProviderUsageFilters(ModuleServiceProvider $provider, string $moduleName): void
    {
        try {
            $filters = $provider->registerUsageFilters();

            if ($filters !== [] && $this->app->bound(UsageFilterRegistryInterface::class)) {
                $this->app->make(UsageFilterRegistryInterface::class)->registerMany(
                    $filters,
                    $moduleName,
                    array_values(array_map(static fn (PagePrefixDTO $prefix): string => $prefix->prefix, $provider->registerPagePrefixes())),
                );
            }
        } catch (Throwable $e) {
            logger()->warning('A module\'s usage filters could not be read; none is sent.', [
                'module' => $moduleName,
                'exception' => $e::class,
            ]);
        }
    }

    /**
     * Register publication sources from a module provider.
     */
    private function registerProviderPublicationSources(ModuleServiceProvider $provider, string $moduleName): void
    {
        $sources = $provider->registerPublicationSources();

        if ($sources === []) {
            return;
        }

        if ($this->app->bound(PublicationSourceRegistryInterface::class)) {
            $this->app->make(PublicationSourceRegistryInterface::class)->registerMany($sources, $moduleName);
        }
    }

    /**
     * Register linkable record sources from a module provider.
     */
    private function registerProviderLinkableRecordSources(ModuleServiceProvider $provider, string $moduleName): void
    {
        $sources = $provider->registerLinkableRecordSources();

        if ($sources === []) {
            return;
        }

        if ($this->app->bound(LinkableRecordSourceRegistryInterface::class)) {
            $this->app->make(LinkableRecordSourceRegistryInterface::class)->registerMany($sources, $moduleName);
        }
    }

    /**
     * Register event proposal requests from a module provider.
     */
    private function registerProviderEventProposalRequests(ModuleServiceProvider $provider, string $moduleName): void
    {
        $requests = $provider->registerEventProposalRequests();

        if ($requests === []) {
            return;
        }

        if ($this->app->bound(EventProposalRequestRegistryInterface::class)) {
            $this->app->make(EventProposalRequestRegistryInterface::class)->registerMany($requests, $moduleName);
        }
    }

    /**
     * Register registration form fields from a module provider.
     */
    private function registerProviderRegistrationFields(ModuleServiceProvider $provider, string $moduleName): void
    {
        $fields = $provider->registerRegistrationFields();

        if ($fields === []) {
            return;
        }

        if ($this->app->bound(RegistrationFieldRegistryInterface::class)) {
            $this->app->make(RegistrationFieldRegistryInterface::class)->registerMany($fields, $moduleName);
        }
    }

    /**
     * Register knowledge capabilities from a module provider.
     */
    private function registerProviderKnowledgeCapabilities(ModuleServiceProvider $provider, string $moduleName): void
    {
        $capabilities = $provider->registerKnowledgeCapabilities();

        if ($capabilities === []) {
            return;
        }

        if ($this->app->bound(KnowledgeCapabilityRegistryInterface::class)) {
            $this->app->make(KnowledgeCapabilityRegistryInterface::class)->registerMany($capabilities, $moduleName);
        }
    }

    /**
     * Register mail categories from a module provider, under the module's prefix.
     */
    private function registerProviderMailCategories(ModuleServiceProvider $provider, string $moduleName): void
    {
        $categories = $provider->registerMailCategories();

        if ($categories === []) {
            return;
        }

        if ($this->app->bound(MailCategoryRegistryInterface::class)) {
            $this->app->make(MailCategoryRegistryInterface::class)->registerMany($categories, $moduleName);
        }
    }

    /**
     * Register the editable mails of a module provider (core#1005).
     */
    private function registerProviderEditableMails(ModuleServiceProvider $provider, string $moduleName): void
    {
        $mails = $provider->registerEditableMails();

        if ($mails === []) {
            return;
        }

        if ($this->app->bound(EditableMailRegistryInterface::class)) {
            $this->app->make(EditableMailRegistryInterface::class)->registerMany($mails, $moduleName);
        }
    }

    /**
     * Register the usage events a module declares (core#943).
     */
    private function registerProviderUsageEvents(ModuleServiceProvider $provider, string $moduleName): void
    {
        $definitions = $provider->registerUsageEvents();

        if ($definitions === []) {
            return;
        }

        if ($this->app->bound(UsageEventCatalogInterface::class)) {
            $this->app->make(UsageEventCatalogInterface::class)->registerMany($definitions, $moduleName);
        }
    }

    /**
     * Register the middleware a module declares as public (core#998). A declaration that cannot be
     * read counts as nothing declared.
     */
    private function registerProviderPublicMiddleware(ModuleServiceProvider $provider, string $moduleName, string $namespace): void
    {
        if (! $this->app->bound(PublicMiddlewareRegistryInterface::class)) {
            return;
        }

        $registry = $this->app->make(PublicMiddlewareRegistryInterface::class);

        try {
            $classes = $provider->publicMiddleware();
        } catch (Throwable $e) {
            $registry->unreadable($moduleName, $e::class);

            return;
        }

        if ($classes === []) {
            return;
        }

        $registry->registerMany($classes, $moduleName, $namespace);
    }

    /**
     * Register navigation from a module provider.
     */
    private function registerProviderNavigation(ModuleServiceProvider $provider): void
    {
        $navigation = $provider->registerNavigation();

        if ($navigation === []) {
            return;
        }

        if ($this->app->bound(ModuleNavigationRegistryInterface::class)) {
            $navigationRegistry = $this->app->make(ModuleNavigationRegistryInterface::class);
            $navigationRegistry->registerMany($navigation);
        }
    }

    /**
     * Convert a module PermissionDTO to a PermissionDefinitionDTO.
     */
    private function convertPermissionDTO(PermissionDTO $dto): PermissionDefinitionDTO
    {
        // Parse the permission name to extract resource and action
        // Module permissions use format: "resource.action" (e.g., "announcements.view")
        $parts = explode('.', $dto->name);
        $resource = $parts[0];
        $action = $parts[1] ?? $dto->name;

        // Build the full key with module prefix
        $key = $dto->module !== null
            ? "{$dto->module}:{$dto->name}"
            : $dto->name;

        return new PermissionDefinitionDTO(
            key: $key,
            label: $dto->label,
            resource: $resource,
            action: $action,
            module: $dto->module,
            defaultRoles: $dto->roles,
            description: $dto->description,
            group: $dto->group,
            adminOnly: $dto->adminOnly,
        );
    }

    /**
     * Get the provider instance for a loaded module.
     */
    public function getProvider(string $moduleName): ?ModuleServiceProvider
    {
        return $this->loadedProviders[$moduleName] ?? null;
    }

    /**
     * The module's provider, to ask what it declares: the loaded one or, for a disabled module, one
     * built only for that, neither registered nor booted (core#1070). Null when there is none to ask:
     * its files or its class are missing, or it is not compatible, and then none of its code runs. Its
     * translations are there to answer with (core#1379).
     */
    public function providerOf(Module $module): ?ModuleServiceProvider
    {
        $loaded = $this->getProvider($module->name()->value);

        if ($loaded instanceof ModuleServiceProvider) {
            return $loaded;
        }

        if (! $this->app->make(ModuleCompatibilityServiceInterface::class)->checkInstalled($module->name())->isCompatible()) {
            return null;
        }

        try {
            $path = $this->paths->resolve($module);
            $provider = $this->buildProvider($module, $path);

            if ($provider instanceof ModuleServiceProvider) {
                $this->registerTranslationNamespace($provider->moduleName(), $path.'/lang');
            }

            return $provider;
        } catch (ModuleNotFoundException) {
            return null;
        }
    }

    private function buildProvider(Module $module, string $modulePath): ?ModuleServiceProvider
    {
        $providerClass = $module->namespace().'\\'.$module->provider();

        // Register autoloader for module namespace
        ModuleAutoloader::register($module->namespace(), $modulePath.'/src');

        if (! class_exists($providerClass)) {
            return null;
        }

        // ServiceProviders require the $app parameter - use direct instantiation
        /** @var ModuleServiceProvider $provider */
        $provider = new $providerClass($this->app);

        return $provider;
    }

    /**
     * Whether boot() would load the module now: enabled and compatible. Read afresh, since the
     * list this process booted with may be stale (another process may have enabled or disabled
     * it since, e.g. while a queue worker runs). It resets the resolver for the whole process,
     * so it is for one-off decisions (once per seeding), never for every request or listener.
     */
    public function loads(string $moduleName): bool
    {
        $this->resolver->reset();

        return in_array($moduleName, $this->resolver->names(), true);
    }

    /**
     * The enabled modules this process booted with, so a long-running one (a queue worker) can
     * tell when they changed under it. A module that failed to boot still counts: booting again
     * would fail the same way, so it is no reason to start over. Null when boot() never ran.
     */
    public function bootedFingerprint(): ?ModuleSetFingerprint
    {
        return $this->bootedWith;
    }

    /**
     * Check if a module is loaded.
     */
    public function isLoaded(string $moduleName): bool
    {
        return isset($this->loadedProviders[$moduleName]);
    }

    /**
     * Get all loaded module names.
     *
     * @return array<string>
     */
    public function loadedModules(): array
    {
        return array_keys($this->loadedProviders);
    }

    /**
     * Get all loaded providers.
     *
     * @return array<string, ModuleServiceProvider>
     */
    public function getLoadedProviders(): array
    {
        return $this->loadedProviders;
    }

    /**
     * Enabled and compatible modules; the resolver owns the module cache.
     *
     * @return array<Module>
     */
    private function getEnabledModules(): array
    {
        return $this->resolver->modules();
    }
}
