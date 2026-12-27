<?php

declare(strict_types=1);

namespace App\Modules;

use App\Application\Activity\Contracts\ActivitySourceInterface;
use App\Application\Analytics\DTOs\UsageEventDefinitionDTO;
use App\Application\Analytics\DTOs\UsageFilterDTO;
use App\Application\AnnouncedContent\Contracts\AnnouncedContentSourceInterface;
use App\Application\Association\Fees\Contracts\FeeScheduleProviderInterface;
use App\Application\Association\Grants\Contracts\ReceivedGrantsProviderInterface;
use App\Application\Authorization\Contracts\AssociationMemberCountProviderInterface;
use App\Application\Authorization\Contracts\AssociationMemberHistoryProviderInterface;
use App\Application\Bots\Contracts\BotInterface;
use App\Application\Calendar\Contracts\CalendarAttendanceSourceInterface;
use App\Application\Calendar\Contracts\CalendarEntrySourceInterface;
use App\Application\Content\Contracts\EditorTextSourceInterface;
use App\Application\EventParticipants\Contracts\EventParticipantSourceInterface;
use App\Application\Knowledge\Contracts\KnowledgeCapabilityInterface;
use App\Application\Legal\Contracts\PrivacyPolicyPiecesInterface;
use App\Application\Linking\Contracts\LinkableRecordSourceInterface;
use App\Application\Mail\Content\Contracts\EditableMailInterface;
use App\Application\Mail\Contracts\MailSubjectTitleSourceInterface;
use App\Application\Mail\DTOs\MailCategoryDTO;
use App\Application\Media\Contracts\MediaUsageSourceInterface;
use App\Application\Messaging\Contracts\ConversationContextInterface;
use App\Application\Messaging\Contracts\ConversationPartyInterface;
use App\Application\Modules\DTOs\ModuleRouteDTO;
use App\Application\Modules\DTOs\NavigationItemDTO;
use App\Application\Modules\DTOs\PagePrefixDTO;
use App\Application\Modules\DTOs\PanelScriptDTO;
use App\Application\Modules\DTOs\PermissionDTO;
use App\Application\Modules\DTOs\SlotRegistrationDTO;
use App\Application\Modules\Services\ModuleSettingsConfigInterface;
use App\Application\Payments\Contracts\PaymentSourceInterface;
use App\Application\PeriodActivities\Contracts\PeriodActivitySourceInterface;
use App\Application\PeriodTotals\Contracts\PeriodTotalsSourceInterface;
use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\Profiles\Contracts\ProfileBadgeSourceInterface;
use App\Application\Profiles\Contracts\ProfileSectionInterface;
use App\Application\Profiles\Contracts\ProfileStatInterface;
use App\Application\Proposals\Contracts\EventProposalRequestInterface;
use App\Application\Publications\Contracts\PublicationSourceInterface;
use App\Application\Realtime\Contracts\RealtimeChannelInterface;
use App\Application\Registration\Contracts\RegistrationFieldInterface;
use App\Application\Search\Contracts\IndexedSearchSourceInterface;
use App\Application\SiteBlocks\Contracts\SiteBlockInterface;
use App\Application\SiteNotifications\Contracts\NamedPeopleSourceInterface;
use App\Application\Surveys\Contracts\SurveySubjectSourceInterface;
use App\Domain\Modules\Enums\ModuleRemoval;
use Filament\Pages\Page;
use Filament\Schemas\Components\Component;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

abstract class ModuleServiceProvider extends ServiceProvider
{
    /**
     * Get the module name (kebab-case).
     */
    abstract public function moduleName(): string;

    /**
     * Get the module's base path.
     */
    protected function modulePath(string $path = ''): string
    {
        $basePath = config('modules.path').'/'.$this->moduleName();

        return $path !== '' ? $basePath.'/'.ltrim($path, '/') : $basePath;
    }

    /**
     * Get the module's base path (public accessor).
     */
    public function getModulePath(): string
    {
        return $this->modulePath();
    }

    public function register(): void
    {
        $configPath = $this->modulePath('config/module.php');

        if (file_exists($configPath)) {
            $this->forceLoadConfig($configPath, 'modules.'.$this->moduleName());
        }

        // Release defaults (config/settings.php) with the values saved in the panel on top; a queue
        // worker reads them again before each job once any setting changed (core#825)
        $this->app->make(ModuleSettingsConfigInterface::class)->publish($this->moduleName(), $this->modulePath());
    }

    /**
     * Load a config file even when config:cache is active.
     *
     * mergeConfigFrom() is a no-op after config:cache because
     * the repository ignores new files. This method uses
     * config()->set() which always works.
     */
    protected function forceLoadConfig(string $path, string $key): void
    {
        if (! file_exists($path)) {
            return;
        }

        $config = require $path;
        config()->set($key, array_merge($config, config($key, [])));
    }

    public function boot(): void
    {
        $this->loadRoutes();
        $this->loadViews();
        $this->loadTranslations();
        $this->loadMigrations();
        $this->loadPolicies();
    }

    protected function loadRoutes(): void
    {
        $webRoutes = $this->modulePath('routes/web.php');
        $apiRoutes = $this->modulePath('routes/api.php');

        if (file_exists($webRoutes)) {
            Route::middleware('web')
                ->group($webRoutes);
        }

        if (file_exists($apiRoutes)) {
            Route::middleware('api')
                ->prefix('api')
                ->group($apiRoutes);
        }
    }

    protected function loadViews(): void
    {
        $viewsPath = $this->modulePath('resources/views');

        if (is_dir($viewsPath)) {
            $this->loadViewsFrom($viewsPath, $this->moduleName());
        }
    }

    protected function loadTranslations(): void
    {
        $langPath = $this->modulePath('lang');

        if (is_dir($langPath)) {
            $this->loadTranslationsFrom($langPath, $this->moduleName());
        }
    }

    protected function loadMigrations(): void
    {
        $migrationsPath = $this->modulePath('database/migrations');

        if (is_dir($migrationsPath)) {
            $this->loadMigrationsFrom($migrationsPath);
        }
    }

    protected function loadPolicies(): void
    {
        foreach ($this->registerPolicies() as $model => $policy) {
            Gate::policy($model, $policy);
        }
    }

    // ==================
    // Lifecycle Hooks
    // ==================

    /**
     * Not called by the core: enabling a module runs its migrations and seeders,
     * not this hook. Kept so existing overrides still compile.
     */
    public function onEnable(): void
    {
        // Override in subclass
    }

    /**
     * Not called by the core: disabling a module does not run this hook.
     * Kept so existing overrides still compile.
     */
    public function onDisable(): void
    {
        // Override in subclass
    }

    // ==================
    // Module Integration
    // ==================

    /**
     * Register policies provided by this module.
     * Override in subclass to provide model policies.
     *
     * @return array<class-string, class-string> Map of model class to policy class
     */
    public function registerPolicies(): array
    {
        return [];
    }

    /**
     * Register permissions provided by this module.
     *
     * @return array<PermissionDTO>
     */
    public function registerPermissions(): array
    {
        return [];
    }

    /**
     * Register navigation items provided by this module.
     *
     * @return array<NavigationItemDTO>
     */
    public function registerNavigation(): array
    {
        return [];
    }

    /**
     * Register slot components provided by this module.
     * Slots allow modules to inject Vue components into layout positions.
     *
     * @return array<SlotRegistrationDTO>
     */
    public function registerSlots(): array
    {
        return [];
    }

    /**
     * Get the Filament form schema for module settings, rendered by the core's generic module
     * settings page. That page is only a fallback for modules without a page of their own:
     * once getSettingsPage() declares one, this schema is no longer used.
     *
     * @return array<Component>
     */
    public function getSettingsSchema(): array
    {
        return [];
    }

    /**
     * The module's own settings page in the «Configuración» cluster, guarded by a permission of
     * the module. The «Configuración» button of the modules page opens it, and the generic
     * settings page no longer edits the module.
     *
     * The page must be one of this provider's registerFilamentPages() (never a page of the core or of
     * another module) and join App\Filament\Clusters\SettingsCluster; otherwise neither page edits
     * the module's settings (it fails closed and logs a warning).
     *
     * @return class-string<Page>|null
     */
    public function getSettingsPage(): ?string
    {
        return null;
    }

    /**
     * Whether this module is the site's cookie consent provider: its frontend registers itself
     * with `registerCookieConsentProvider()` from `@/contracts/cookieConsent`. The core shares it
     * as the Inertia prop `cookieConsentModule`, so a page that has none never waits for a banner
     * (core#700), whatever the module is called.
     */
    public function providesCookieConsent(): bool
    {
        return false;
    }

    /**
     * Register page prefixes provided by this module.
     * Allows module Vue pages to be resolved by Inertia. With usesCoreLayout the core renders
     * its persistent DefaultLayout around them, and the pages must not wrap one of their own.
     *
     * @return array<PagePrefixDTO>
     */
    public function registerPagePrefixes(): array
    {
        return [];
    }

    /**
     * Register public routes for menu item configuration.
     * Allows module routes to appear in the menu item dropdown.
     *
     * @return array<ModuleRouteDTO>
     */
    public function registerRoutes(): array
    {
        return [];
    }

    /**
     * Register calendar sources provided by this module.
     * Allows module entries to appear in the public calendars.
     *
     * @return array<class-string<CalendarEntrySourceInterface>>
     */
    public function registerCalendarSources(): array
    {
        return [];
    }

    /**
     * Register calendar attendance sources provided by this module.
     * Tell the core which public calendar entries each person takes part in, for their
     * personal calendar ("only mine" filter and subscription feed).
     *
     * @return array<class-string<CalendarAttendanceSourceInterface>>
     */
    public function registerCalendarAttendanceSources(): array
    {
        return [];
    }

    /**
     * Register the event participant sources this module offers (core#1004): who takes part in an
     * event through it (its registrations, the players and directors of the event's tables…), for
     * the event's surveys and any other consumer, which read them through EventParticipantsInterface.
     *
     * @return array<class-string<EventParticipantSourceInterface>>
     */
    public function registerEventParticipantSources(): array
    {
        return [];
    }

    /**
     * Register the announced content sources this module offers (core#1169): whether something it
     * announced (a survey, a forum discussion) can still be announced, asked by whoever sends the
     * announcement right before each send, through AnnouncedContentInterface. Each type starts with
     * the module name and a dot (`<module>.discussion`) and goes in the event that announces it. See
     * docs/modules/announced-content.md.
     *
     * @return array<class-string<AnnouncedContentSourceInterface>>
     */
    public function registerAnnouncedContentSources(): array
    {
        return [];
    }

    /**
     * Register the sources that say which records of this module still are somebody (core#1216), one per
     * type its notices name with PersonReference::of(). With one, a notice stored while the person is
     * being erased is forgotten too. Without it, that notice keeps the name until its time is up. See
     * docs/modules/site-notifications.md.
     *
     * @return array<class-string<NamedPeopleSourceInterface>>
     */
    public function registerNamedPeopleSources(): array
    {
        return [];
    }

    /**
     * Register the sources that say what the things this module tells people about are called now
     * (core#1229), for the list of what each person muted: one per type of its mail subjects
     * (MailSubjectDTO). Without one, the core shows the title of the activity source of the same type
     * or the one stored when the thing was muted. See docs/modules/mail-categories.md.
     *
     * @return array<class-string<MailSubjectTitleSourceInterface>>
     */
    public function registerMailSubjectTitleSources(): array
    {
        return [];
    }

    /**
     * Register the period activity sources this module offers (core#1021): the activities the
     * association held through it (games, campaign sessions, tournaments), asked by date for the
     * yearly activity report and any other summary, which read them through PeriodActivitiesInterface.
     * Each type starts with the module name and a dot (`<module>.tournament`); nothing in draft or
     * cancelled, never a person's name. See docs/modules/period-activities.md.
     *
     * @return array<class-string<PeriodActivitySourceInterface>>
     */
    public function registerPeriodActivitySources(): array
    {
        return [];
    }

    /**
     * Register the period totals sources this module offers (core#1333): how much there was of what
     * it keeps in a period (surveys answered, forum posts, bookings), only as figures, for the yearly
     * activity report and any other summary, which read them through PeriodTotalsInterface. Each type
     * starts with the module name and a dot (`<module>.activity`); never an id, a name or a title.
     * See docs/modules/period-totals.md.
     *
     * @return array<class-string<PeriodTotalsSourceInterface>>
     */
    public function registerPeriodTotalsSources(): array
    {
        return [];
    }

    /**
     * The fee schedule provider this module offers, if any (core#1018): the fees in force, for the
     * transparency portal and any other consumer, which read them through FeeScheduleInterface.
     * One module at most may offer it: when two do, neither counts and the fees are unavailable.
     *
     * @return class-string<FeeScheduleProviderInterface>|null
     */
    public function registerFeeScheduleProvider(): ?string
    {
        return null;
    }

    /**
     * The provider of the grants the association receives this module offers, if any (core#1026): what
     * was awarded, received and returned, for the transparency portal and any other consumer, which
     * read them through ReceivedGrantsInterface. One module at most may offer it: when two do, neither
     * counts and the grants are unavailable.
     *
     * @return class-string<ReceivedGrantsProviderInterface>|null
     */
    public function registerReceivedGrantsProvider(): ?string
    {
        return null;
    }

    /**
     * The association member count provider this module offers, if any (core#1017): how many
     * members its members register holds now, with or without an account, read by consumers through
     * AssociationMemberCountInterface. One module at most may offer it: when two do, neither counts
     * and the count is unavailable (never the role's holders instead).
     *
     * @return class-string<AssociationMemberCountProviderInterface>|null
     */
    public function registerAssociationMemberCountProvider(): ?string
    {
        return null;
    }

    /**
     * The association member history provider this module offers, if any (core#1022): which accounts
     * its members register held as members on a day, and who joined and left in a period, read by
     * consumers through AssociationMemberHistoryInterface. The module that offers it also offers the
     * count above. One module at most may offer it: when two do, neither counts and the history is
     * unavailable (never the role's history instead).
     *
     * @return class-string<AssociationMemberHistoryProviderInterface>|null
     */
    public function registerAssociationMemberHistoryProvider(): ?string
    {
        return null;
    }

    /**
     * Register indexed search sources provided by this module.
     * Allows module records to be found in the global site search; each type is prefixed with the module.
     *
     * @return array<class-string<IndexedSearchSourceInterface>>
     */
    public function registerSearchSources(): array
    {
        return [];
    }

    /**
     * Register media usage sources provided by this module.
     * Tells the panel media library which of the module's records use stored files and which folders it claims;
     * each type is prefixed with the module.
     *
     * @return array<class-string<MediaUsageSourceInterface>>
     */
    public function registerMediaSources(): array
    {
        return [];
    }

    /**
     * Register editor text sources provided by this module.
     * Tells the core which of the module's texts are written with a rich editor, so the command that moves
     * editor images to Cloudinary moves theirs too and never deletes a local copy one of them still names;
     * each type is prefixed with the module.
     *
     * @return array<class-string<EditorTextSourceInterface>>
     */
    public function registerEditorTextSources(): array
    {
        return [];
    }

    /**
     * Register the private real-time channels this module offers (core#493).
     * Each name starts with the module name and a dot (`<module>.discussion.{discussion}`); the core checks every
     * subscription with the channel's authorize() and fails closed. Messages carry only ids and numbers.
     *
     * @return array<class-string<RealtimeChannelInterface>>
     */
    public function registerRealtimeChannels(): array
    {
        return [];
    }

    /**
     * Register the site blocks this module offers for the footer and the popups (core#696).
     * Each key starts with the module name and a dot (`<module>.subscribe`); a module block only
     * uses flat settings fields. A block that cannot be drawn is left out of the page, never breaks it.
     *
     * @return array<class-string<SiteBlockInterface>>
     */
    public function registerSiteBlocks(): array
    {
        return [];
    }

    /**
     * Declare which of this module's middleware never refuse a guest (core#998). A module that pushes
     * one to the `web` group (a banner, a script injector) would otherwise make every page count as
     * one that may refuse guests, and no page could carry a heatmap. Only list a middleware that
     * lets every visitor through, signed in or not: it is trusted for that. Classes outside the
     * module's namespace or that do not exist are ignored with a warning; a middleware of the core
     * or of another module cannot be declared here. See docs/analytics.md (Heatmaps).
     *
     * @return list<class-string>
     */
    public function publicMiddleware(): array
    {
        return [];
    }

    /**
     * Register the bots this module offers (core#863): accounts that are not people and act for the
     * site. Each key starts with the module name and a dot (`<module>.<name>`); a bot whose key is
     * not the module's, or that cannot be built, is left out with a warning.
     *
     * @return array<class-string<BotInterface>>
     */
    public function registerBots(): array
    {
        return [];
    }

    /**
     * Register the kinds of things people may talk about privately (core#905): «a request to join a
     * campaign». Each type starts with the module name and a dot; the core keeps one conversation per
     * thing and stores and draws everything. See docs/modules/messaging.md.
     *
     * @return array<class-string<ConversationContextInterface>>
     */
    public function registerConversationContexts(): array
    {
        return [];
    }

    /**
     * Register the groups of accounts that take part in context conversations as one (core#905):
     * «the direction of a campaign». Each type starts with the module name and a dot.
     *
     * @return array<class-string<ConversationPartyInterface>>
     */
    public function registerConversationParties(): array
    {
        return [];
    }

    /**
     * Register the sections this module draws on public profiles (core#742).
     * Each key starts with the module name and a dot (`<module>.latest_posts`); a section decides
     * for the person viewing, with the module's own access service, and never shows anything private
     * about the owner. A section that cannot be drawn is left out of the profile, never breaks it.
     *
     * @return array<class-string<ProfileSectionInterface>>
     */
    public function registerProfileSections(): array
    {
        return [];
    }

    /**
     * Register the counters this module shows on public profiles (core#742), apart from its
     * sections. Same key rules; a count is for the person viewing, and null when there is nothing
     * to show.
     *
     * @return array<class-string<ProfileStatInterface>>
     */
    public function registerProfileStats(): array
    {
        return [];
    }

    /**
     * Register the sources of featured badges this module gives public profiles (core#776). Badge
     * keys start with the module name and a dot (`<module>.first-game`). The core asks each source
     * once per page with every author whose profile the viewer may see, and draws at most three
     * badges per account under the name, on the profile card and next to authors elsewhere.
     *
     * @return array<class-string<ProfileBadgeSourceInterface>>
     */
    public function registerProfileBadgeSources(): array
    {
        return [];
    }

    /**
     * Register survey subject sources provided by this module.
     * Allows module records (tables, tournaments…) to be surveyed by the surveys module.
     *
     * @return array<class-string<SurveySubjectSourceInterface>>
     */
    public function registerSurveySubjectSources(): array
    {
        return [];
    }

    /**
     * Register the activity sources this module offers (core#774): who played, ran, organized or
     * attended its things, for the achievements module and any other consumer. Each type starts with
     * the module name and a dot (`<module>.session`); a source only reports what any signed-in member
     * can know exists, and the module calls ActivityPublisherInterface::recorded() whenever a subject's
     * facts may have changed, also when it stops counting.
     *
     * @return array<class-string<ActivitySourceInterface>>
     */
    public function registerActivitySources(): array
    {
        return [];
    }

    /**
     * Register the personal data sources this module offers (core#1055): everything it keeps of a
     * person (accounts, guests by their email), so the core can hand it over and erase it. Each key
     * starts with the module name and a dot (`<module>.participants`). Every module that keeps
     * personal data offers one from its first version; while one of them cannot be built, exports
     * and erasures fail as a whole. See docs/modules/personal-data.md.
     *
     * @return array<class-string<PersonalDataSourceInterface>>
     */
    public function registerPersonalDataSources(): array
    {
        return [];
    }

    /**
     * Register what this module says in the privacy policy about the personal data it keeps (core#1278):
     * its uses, categories, retention periods, recipients, transfers and what happens when somebody leaves,
     * and the phrases it adds to the core's lists. Classes implementing PrivacyPolicyPiecesInterface (extend
     * AbstractPrivacyPolicyPieces). A module that keeps nothing about people offers none and says so with
     * keepsNoPersonalData(): both at once is a contradiction and leaves the module unreadable. See
     * docs/modules/privacy-policy-pieces.md.
     *
     * @return array<class-string<PrivacyPolicyPiecesInterface>>
     */
    public function registerPrivacyPolicyPieces(): array
    {
        return [];
    }

    /**
     * Whether this module keeps nothing about people (core#1083): no names, addresses, phones or
     * free text about a person, nor accounts' ids next to what they did, whether in its tables, in its
     * settings or in an external service it sends them to. Return true only then, and
     * offer no source: both at once is a contradiction, fails every export and erasure and leaves the
     * privacy policy incomplete, naming the module. While a
     * module without sources does not say so, every export and erasure names it as undeclared.
     */
    public function keepsNoPersonalData(): bool
    {
        return false;
    }

    /**
     * What this module leaves pending, or takes with it, if it stops running now (core#1379): work that
     * waits until it is turned on again, or that is lost with its data. One short text for each thing, in
     * plain words and with its number, drawn as text by the panel and by `module:disable`. Nothing to say
     * is an empty list. It only warns: whoever is in charge may go on.
     *
     * Asked too of a module that is off, which is how it is uninstalled, on a provider that was neither
     * registered nor booted: read your tables with the query builder and use your translations, never your
     * routes, configuration or container bindings. No calls to other services, since somebody is waiting.
     *
     * @return list<string>
     */
    public function warningsBeforeRemoval(ModuleRemoval $removal): array
    {
        return [];
    }

    /**
     * Register the payment sources this module offers (core#1024): the payments it received (membership
     * fees, paid registrations), for the treasury module and any other consumer. Each type starts with
     * the module name and a dot (`<module>.fee`); a payment never says who paid it, and the module calls
     * PaymentPublisherInterface whenever one is recorded, changed or withdrawn.
     *
     * @return array<class-string<PaymentSourceInterface>>
     */
    public function registerPaymentSources(): array
    {
        return [];
    }

    /**
     * Declare the filters of this module's pages for usage analytics (core#944): the key, the Inertia
     * component and the values the filter may report (a closed list, a closure that reads it from
     * data, or none for an open filter, whose value is never sent). The page's component calls
     * `trackFilter(key, value)` when somebody changes the filter; anything else is dropped.
     *
     * @return list<UsageFilterDTO>
     */
    public function registerUsageFilters(): array
    {
        return [];
    }

    /**
     * Register publication sources provided by this module.
     * Lets other modules announce the module's records elsewhere (a forum, a channel) and follow their changes.
     *
     * @return array<class-string<PublicationSourceInterface>>
     */
    public function registerPublicationSources(): array
    {
        return [];
    }

    /**
     * Register linkable record sources provided by this module.
     * Lets other modules link their data to the module's records (drafts and panel-only ones
     * included, as each viewer may see them) without depending on the module.
     *
     * @return array<class-string<LinkableRecordSourceInterface>>
     */
    public function registerLinkableRecordSources(): array
    {
        return [];
    }

    /**
     * Register the requests this module adds to event proposals made from the web (core#581).
     * Each key starts with the module name and a dot (`<module>.registrations`); the core draws
     * their fields, checks the values and calls apply() inside the approval transaction.
     *
     * @return array<class-string<EventProposalRequestInterface>>
     */
    public function registerEventProposalRequests(): array
    {
        return [];
    }

    /**
     * Register the optional fields this module adds to the registration form (core#699).
     * Each key starts with the module name and a dot (`<module>.subscribe`); the core draws them
     * (checkboxes, always unticked), checks the values and, once the account exists, dispatches
     * RegistrationFieldsSubmitted for a queued listener. A field that throws is left out.
     *
     * @return array<class-string<RegistrationFieldInterface>>
     */
    public function registerRegistrationFields(): array
    {
        return [];
    }

    /**
     * Declare the usage events this module sends (core#943): `<module>.<thing>.<verb>` names of the
     * module's own, each with the properties it may carry (closed values, counts in buckets,
     * yes/no) and where it may be sent from. Nothing undeclared leaves, an event or a property;
     * renaming one breaks dashboards, so it is a change of API. See docs/modules/usage-events.md.
     *
     * @return list<UsageEventDefinitionDTO>
     */
    public function registerUsageEvents(): array
    {
        return [];
    }

    /**
     * Register knowledge capabilities provided by this module.
     * Guides use them to show only what a person can do; each reuses the domain rule that decides the action.
     *
     * @return array<class-string<KnowledgeCapabilityInterface>>
     */
    public function registerKnowledgeCapabilities(): array
    {
        return [];
    }

    /**
     * Register the mail categories of this module's notifications.
     * Each key starts with "<module name>."; every mail notification of the module returns one
     * of them from HasMailCategory::mailCategory(), so people can turn the optional ones off.
     *
     * @return list<MailCategoryDTO>
     */
    public function registerMailCategories(): array
    {
        return [];
    }

    /**
     * Register the mails of this module whose content the association may change from the panel
     * (core#1005). Each key starts with the module name and a dot (`<module>.membership_expiring`);
     * every mail asks EditableMailContentInterface for its content when it is built and applies it
     * slot by slot with EditableMailMessage. Never register security mails or mails to managers.
     *
     * @return array<class-string<EditableMailInterface>>
     */
    public function registerEditableMails(): array
    {
        return [];
    }

    /**
     * Register the scripts this module loads in the admin panel (core#946): TypeScript entries
     * under `resources/js/panel/`, which defineModuleConfig builds with the rest of the module, each
     * loaded only on the pages it lists (Filament page or resource classes). A panel script bundles
     * what it needs: the panel has no import map, so the build stops if it imports a shared package
     * or the core's public frontend API. Without a build it is left out with a warning, never an
     * error. See docs/modules/panel-scripts.md.
     *
     * @return list<PanelScriptDTO>
     */
    public function registerPanelScripts(): array
    {
        return [];
    }

    /**
     * Register Filament pages provided by this module.
     * Override in subclass to provide Filament pages.
     *
     * @return array<class-string<Page>>
     */
    public function registerFilamentPages(): array
    {
        return [];
    }
}
