<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Modules\DTOs\RejectedModuleDTO;
use App\Application\Modules\Services\EnabledModulesResolverInterface;
use App\Application\Modules\Services\ModulePanelScriptsInterface;
use App\Application\Services\EmailVerificationPolicyInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Application\Services\SiteBrandingServiceInterface;
use App\Application\SiteNotifications\Services\SiteNotificationServiceInterface;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Domain\ValueObjects\HexColor;
use App\Domain\ValueObjects\NeutralPalette;
use App\Filament\Auth\PanelLogin;
use App\Filament\Auth\TwoFactorAuthenticationProvider;
use App\Filament\Pages\KnowledgeBasePage;
use App\Filament\Pages\ModulesPage;
use App\Filament\Pages\SiteSettings;
use App\Filament\Support\ActiveNavigationGroup;
use App\Filament\Support\ClusteredPageRedirects;
use App\Filament\Support\InitialsAvatarProvider;
use App\Filament\Support\PanelCreateMenu;
use App\Filament\Support\PanelGlobalSearchProvider;
use App\Filament\Support\PanelNavigationGroups;
use App\Filament\Support\PanelSidebarMode;
use App\Filament\View\PrimaryFill;
use App\Filament\View\ReadablePrimaryShades;
use App\Http\Middleware\ApplyImpersonation;
use App\Http\Middleware\AuthenticatePanel;
use App\Http\Middleware\EnsureSessionPassedTwoFactor;
use App\Http\Middleware\RecordAccountUse;
use App\Http\Middleware\RedirectImpersonatedAccountWithoutPanelAccess;
use App\Http\Middleware\SecurityHeadersMiddleware;
use App\Infrastructure\Analytics\AnalyticsBrowserConfig;
use App\Infrastructure\Impersonation\ImpersonatedName;
use App\Infrastructure\Impersonation\ImpersonationContext;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Modules\ModuleAutoloader;
use App\Modules\ModuleServiceProvider;
use App\View\Modules\CompatibilityIssueFormatter;
use Filament\Facades\Filament;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\MenuItem;
use Filament\Navigation\NavigationGroup;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Filament\Widgets\Widget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Vite;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class AdminPanelProvider extends PanelProvider
{
    /**
     * Cache for enabled module names to avoid multiple repository calls.
     *
     * @var array<string>|null
     */
    private ?array $enabledModuleNamesCache = null;

    public function panel(Panel $panel): Panel
    {
        $panel = $panel
            ->default()
            ->id('admin')
            ->path('admin')
            // The core's login page: Filament's own second-factor step, backed by the core service (core#770)
            ->login(PanelLogin::class)
            ->multiFactorAuthentication([new TwoFactorAuthenticationProvider], isRequired: false)
            ->brandName(fn (): string => app(SiteBrandingServiceInterface::class)->siteName().' Admin')
            ->brandLogo(fn (): ?string => $this->getBrandLogo('site_logo_light'))
            ->darkModeBrandLogo(fn (): ?string => $this->getBrandLogo('site_logo_dark'))
            ->brandLogoHeight('2.5rem')
            ->homeUrl('/')
            ->userMenuItems([
                MenuItem::make()
                    ->label(__('filament.user_menu.profile'))
                    ->icon('heroicon-o-user-circle')
                    ->url(fn (): string => route('profile.show'))
                    ->openUrlInNewTab(),
                MenuItem::make()
                    ->label(__('filament.user_menu.visit_site'))
                    ->icon('heroicon-o-globe-alt')
                    ->url('/')
                    ->openUrlInNewTab(),
                MenuItem::make()
                    ->label(__('filament.user_menu.help'))
                    ->icon('heroicon-o-lifebuoy')
                    ->url(fn (): string => KnowledgeBasePage::getUrl()),
            ])
            // Livewire's path limit, answered with this status in bootstrap/app.php (core#1349)
            ->registerErrorNotification(
                title: static fn (): string => __('filament.nested_text_refused.title'),
                body: static fn (): string => __('filament.nested_text_refused.body'),
                statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
            )
            // Why a request was refused, by its status (LimitLivewireRequests, core#1351)
            ->registerErrorNotification(
                title: static fn (): string => __('filament.request_refused.too_many_changes.title'),
                body: static fn (): string => __('filament.request_refused.too_many_changes.body'),
                statusCode: Response::HTTP_BAD_REQUEST,
            )
            ->registerErrorNotification(
                title: static fn (): string => __('filament.request_refused.session_over.title'),
                body: static fn (): string => __('filament.request_refused.session_over.body'),
                statusCode: Response::HTTP_UNAUTHORIZED,
            )
            ->registerErrorNotification(
                title: static fn (): string => __('filament.request_refused.forbidden.title'),
                body: static fn (): string => __('filament.request_refused.forbidden.body'),
                statusCode: Response::HTTP_FORBIDDEN,
            )
            ->registerErrorNotification(
                title: static fn (): string => __('filament.request_refused.too_large.title'),
                body: static fn (): string => __('filament.request_refused.too_large.body'),
                statusCode: Response::HTTP_REQUEST_ENTITY_TOO_LARGE,
            )
            ->registerErrorNotification(
                title: static fn (): string => __('filament.request_refused.too_many_requests.title'),
                body: static fn (): string => __('filament.request_refused.too_many_requests.body'),
                statusCode: Response::HTTP_TOO_MANY_REQUESTS,
            )
            ->globalSearch(PanelGlobalSearchProvider::class)
            ->globalSearchKeyBindings(['command+k', 'ctrl+k'])
            ->globalSearchFieldKeyBindingSuffix()
            ->favicon(fn (): string => $this->getFavicon())
            ->colors([
                'primary' => $this->getPrimaryColor(),
                'gray' => NeutralPalette::SHADES,
            ])
            ->darkMode(true)
            ->defaultAvatarProvider(InitialsAvatarProvider::class)
            ->sidebarCollapsibleOnDesktop(fn (): bool => $this->getSidebarMode() === PanelSidebarMode::Icons)
            ->sidebarFullyCollapsibleOnDesktop(fn (): bool => $this->getSidebarMode() === PanelSidebarMode::Hidden)
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->navigationGroups($this->getNavigationGroups())
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->discoverClusters(in: app_path('Filament/Clusters'), for: 'App\\Filament\\Clusters')
            ->pages([
                ...$this->discoverModulePages(),
            ])
            ->authenticatedRoutes(static fn (Panel $panel) => ClusteredPageRedirects::register($panel))
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->widgets($this->discoverModuleWidgets())
            ->middleware([
                // The site's security headers, Content-Security-Policy included (core#932), and its
                // Permissions-Policy: the camera only on pages that declare it (core#929). First, so
                // every answer of the panel carries them, also those another middleware ends early
                SecurityHeadersMiddleware::forPanel(),
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                // Before the impersonation applies, as in the web group (core#768)
                EnsureSessionPassedTwoFactor::class,
                // Before the session check and Filament's Authenticate, so the panel opens
                // (or not) for the impersonated account, never for the administrator
                ApplyImpersonation::class,
                // The impersonated account without panel access goes to the site, where the band is
                RedirectImpersonatedAccountWithoutPanelAccess::class,
                // Resolves to AuthenticatePanelImpersonatorSession (ImpersonationServiceProvider)
                AuthenticateSession::class,
                // Once the session is known to be good and whose it really is (core#1060)
                RecordAccountUse::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                // Filament's, sending to «Seguridad» rather than the 403 when only two-factor is missing (core#772)
                // Persistent: Livewire repeats it on every request, by the exact name of the class (core#1375)
                AuthenticatePanel::class,
            ], isPersistent: true)
            // Usage analytics (core#942), only while the panel is measured
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): string => $this->usageAnalyticsScript(),
            )
            // The main button's colours, for what the theme fills with the primary colour (core#1108)
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                static fn (): string => PrimaryFill::style(),
            )
            // The shades text and focus rings are written with, readable whatever the site's colour (core#1118)
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                static fn (): string => ReadablePrimaryShades::style(),
            )
            // Module scripts, each only on the pages that ask for it (core#946)
            ->renderHook(
                PanelsRenderHook::SCRIPTS_AFTER,
                static fn (array $scopes = []): string => app(ModulePanelScriptsInterface::class)->tagsFor($scopes),
            )
            // Static JS is served as immutable for a year, so the script URL changes with its content.
            // A missing script leaves the URL unversioned: a 404 for the script, not a broken panel.
            // Our own scripts live in public/js/admin. public/js/filament is where filament:upgrade
            // publishes Filament's assets.
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): string => '<style>
                        /* Time picker input wrapper - focus ring with Filament primary color */
                        .time-picker-input-wrapper:focus-within {
                            box-shadow: 0 0 0 2px var(--primary-600);
                        }
                        .dark .time-picker-input-wrapper:focus-within {
                            box-shadow: 0 0 0 2px var(--primary-500);
                        }

                        /* Time wheel picker - iOS style with infinite scroll */

                        /* Header with background */
                        .time-wheel-header {
                            background: rgb(249 250 251);
                        }
                        .dark .time-wheel-header {
                            background: rgb(55 65 81);
                        }

                        .time-wheel-container {
                            position: relative;
                            height: 160px; /* 5 items visible */
                        }

                        /* Scrollable wheel */
                        .time-wheel {
                            height: 100%;
                            overflow-y: scroll;
                            -webkit-overflow-scrolling: touch;
                            scrollbar-width: none;
                            -ms-overflow-style: none;
                        }
                        .time-wheel::-webkit-scrollbar {
                            display: none;
                        }

                        /* Each time item */
                        .time-wheel-item {
                            display: flex;
                            align-items: center;
                            justify-content: center;
                            height: 32px;
                            width: 100%;
                            font-size: 1rem;
                            font-weight: 500;
                            color: rgb(55 65 81);
                            background: transparent;
                            border: none;
                            cursor: pointer;
                            transition: color 0.15s ease;
                        }
                        .time-wheel-item:hover {
                            color: rgb(17 24 39);
                        }
                        .dark .time-wheel-item {
                            color: rgb(156 163 175);
                        }
                        .dark .time-wheel-item:hover {
                            color: rgb(229 231 235);
                        }

                        /* Selection indicator bar - centered at 64px (2 items from top) */
                        .time-wheel-indicator {
                            position: absolute;
                            top: 64px;
                            left: 0;
                            right: 0;
                            height: 32px;
                            border-top: 1px solid rgb(209 213 219);
                            border-bottom: 1px solid rgb(209 213 219);
                            background: rgba(249 250 251 / 0.5);
                            pointer-events: none;
                            z-index: 1;
                        }
                        .dark .time-wheel-indicator {
                            border-color: rgb(75 85 99);
                            background: rgba(55 65 81 / 0.5);
                        }

                        /* Fade masks for top and bottom */
                        .time-wheel-container::before,
                        .time-wheel-container::after {
                            content: "";
                            position: absolute;
                            left: 0;
                            right: 0;
                            height: 40px;
                            pointer-events: none;
                            z-index: 2;
                        }
                        .time-wheel-container::before {
                            top: 0;
                            background: linear-gradient(to bottom, rgb(255 255 255) 0%, transparent 100%);
                        }
                        .time-wheel-container::after {
                            bottom: 0;
                            background: linear-gradient(to top, rgb(255 255 255) 0%, transparent 100%);
                        }
                        .dark .time-wheel-container::before {
                            background: linear-gradient(to bottom, rgb(31 41 55) 0%, transparent 100%);
                        }
                        .dark .time-wheel-container::after {
                            background: linear-gradient(to top, rgb(31 41 55) 0%, transparent 100%);
                        }
                    </style>'
                    .'<script src="'.asset('js/admin/time-picker.js').(is_file($script = public_path('js/admin/time-picker.js')) ? '?v='.substr((string) md5_file($script), 0, 12) : '').'"></script>'
            )
            ->renderHook(
                PanelsRenderHook::BODY_START,
                fn (): string => app(SettingsServiceInterface::class)->isMaintenanceModeEnabled()
                    ? view('filament.components.maintenance-banner', [
                        'settingsUrl' => SiteSettings::canAccess() ? SiteSettings::getMaintenanceTabUrl() : null,
                    ])->render()
                    : '',
            )
            ->renderHook(
                PanelsRenderHook::BODY_START,
                fn (): string => $this->impersonationBanner(),
            )
            ->renderHook(
                // The band scrolls away on long pages; the top bar stays (core#600)
                PanelsRenderHook::USER_MENU_BEFORE,
                fn (): string => $this->impersonationBanner('filament.components.impersonation-reminder'),
            )
            ->renderHook(
                PanelsRenderHook::BODY_START,
                // Read on render, never while the panel is being registered
                fn (): string => $this->incompatibleModulesBanner(),
            )
            ->renderHook(
                PanelsRenderHook::SIDEBAR_NAV_END,
                fn (): string => view('filament.components.expand-active-navigation-group', [
                    'group' => ActiveNavigationGroup::label(Filament::getNavigation()),
                ])->render(),
            )
            ->renderHook(
                PanelsRenderHook::GLOBAL_SEARCH_AFTER,
                fn (): string => auth()->check()
                    ? view('filament.components.topbar-actions', [
                        'createGroups' => PanelCreateMenu::groups(),
                        'helpUrl' => KnowledgeBasePage::getUrl(),
                        'siteUrl' => url('/'),
                        'notifications' => $this->notificationsBell(),
                    ])->render()
                    : '',
            );

        // Discover resources from enabled modules
        $this->discoverModuleResources($panel);

        return $panel;
    }

    /**
     * The panel's bell (core#687): the site's bell number (the unread notices new since the
     * person last looked, core#800) and a link to its «Avisos» page, with the texts that say a rise
     * to screen readers. Only where the site would show its own bell (not while the account must
     * verify its email, whose /avisos routes are closed); left out if the number fails.
     *
     * @return array{count: int, badge: string, label: string, labelNew: string, liveOne: string, liveMany: string, url: string, countUrl: string}|null
     */
    private function notificationsBell(): ?array
    {
        $user = auth()->user();

        if (! $user instanceof UserModel) {
            return null;
        }

        try {
            if (app(EmailVerificationPolicyInterface::class)->mustVerify($user)) {
                return null;
            }

            // The site's bell number (core#800): what arrived since the person last looked
            $count = app(SiteNotificationServiceInterface::class)->unseenCount($user);
        } catch (Throwable $exception) {
            Log::warning('The panel bell could not read the new notices; it is left out.', ['exception' => $exception]);

            return null;
        }

        return [
            'count' => $count,
            'badge' => $count > 9 ? '9+' : (string) $count,
            'label' => __('filament.topbar.notifications'),
            'labelNew' => __('filament.topbar.notifications_new'),
            // `:count` kept for the browser, which fills it in when the number rises
            'liveOne' => trans_choice('filament.topbar.notifications_live', 1, ['count' => ':count']),
            'liveMany' => trans_choice('filament.topbar.notifications_live', 2, ['count' => ':count']),
            'url' => route('site-notifications.index'),
            'countUrl' => route('site-notifications.count'),
        ];
    }

    private function getBrandLogo(string $key): ?string
    {
        try {
            $settingsService = app(SettingsServiceInterface::class);
            $logoPath = (string) $settingsService->get($key, '');

            if ($logoPath === '') {
                return null;
            }

            return Storage::disk('images')->url($logoPath);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Get the favicon URL for Filament.
     *
     * Uses custom light favicon if configured, otherwise falls back to static default.
     */
    private function getFavicon(): string
    {
        try {
            $settingsService = app(SettingsServiceInterface::class);
            $faviconPath = (string) $settingsService->get('site_favicon_light', '');

            if ($faviconPath !== '') {
                return Storage::disk('images')->url($faviconPath);
            }
        } catch (Throwable) {
            // Fall through to default
        }

        return '/favicons/light/favicon.ico';
    }

    /**
     * Get the primary color for Filament from settings.
     *
     * @return array<int, string> Shades 50 to 950
     */
    private function getPrimaryColor(): array
    {
        try {
            $settingsService = app(SettingsServiceInterface::class);
            // The one the site settings write, for the site and its mails too (core#1110)
            $color = HexColor::tryFrom((string) $settingsService->get('theme_primary_base_color', '')) ?? new HexColor('#D97706');

            return Color::generateV3Palette((string) $color);
        } catch (Throwable) {
            // Fallback to amber if settings are unavailable
            return Color::Amber;
        }
    }

    private function getSidebarMode(): PanelSidebarMode
    {
        try {
            return PanelSidebarMode::fromSetting(
                app(SettingsServiceInterface::class)->get(PanelSidebarMode::SETTING_KEY)
            );
        } catch (Throwable) {
            return PanelSidebarMode::DEFAULT;
        }
    }

    /**
     * The core's groups (PanelNavigationGroup); modules place their entries in them.
     *
     * @return array<string, NavigationGroup>
     */
    private function getNavigationGroups(): array
    {
        return PanelNavigationGroups::build();
    }

    /**
     * Every signed-in panel user sees it while an enabled module is not loaded because this host cannot run it.
     */
    /**
     * «Estás viendo como X» (core#578): always shown while an administrator impersonates, so the
     * panel never looks like the administrator's own. Simulate has its own colour. The same data
     * draws the compact reminder in the sticky top bar.
     *
     * @param  view-string  $view
     */
    private function impersonationBanner(string $view = 'filament.components.impersonation-banner'): string
    {
        try {
            $context = app(ImpersonationContextInterface::class);
            $target = $context->target();

            if (! $context->isActive() || $target === null) {
                return '';
            }

            $simulate = $context->mode() === ImpersonationMode::Simulate;
            // Only a role view has them (the account that carries them lives for the request alone)
            $roles = app(ImpersonationContext::class)->viewedRoleNames();

            return view($view, [
                'name' => ImpersonatedName::of($target),
                'roles' => $roles === null ? null : implode(', ', $roles),
                'color' => $simulate ? 'warning' : 'info',
                'modeText' => __($simulate ? 'filament.impersonation.banner.simulate' : 'filament.impersonation.banner.read_only'),
            ])->render();
        } catch (Throwable) {
            return '';
        }
    }

    /**
     * Umami's tracker for the panel's own website (core#942); nothing while it is not measured,
     * the browser asks not to be tracked or someone is impersonating.
     */
    private function usageAnalyticsScript(): string
    {
        try {
            $config = app(AnalyticsBrowserConfig::class)->forPanel(request());

            if ($config === null) {
                return '';
            }

            // The rules for browser errors are a built script; without the build, errors stay off
            $config['errorFilterUrl'] = $config['captureErrors'] ? $this->usageErrorsScriptUrl() : null;

            return view('filament.components.usage-analytics', ['config' => $config])->render();
        } catch (Throwable) {
            return '';
        }
    }

    private function usageErrorsScriptUrl(): ?string
    {
        try {
            $url = Vite::asset('resources/js/panel/usageErrors.ts');

            return $url === '' ? null : $url;
        } catch (Throwable) {
            return null;
        }
    }

    private function incompatibleModulesBanner(): string
    {
        try {
            // Not on the login page: module names and versions are for panel users only
            if (! auth()->check()) {
                return '';
            }

            $rejected = app(EnabledModulesResolverInterface::class)->rejected();

            if ($rejected === []) {
                return '';
            }

            $formatter = app(CompatibilityIssueFormatter::class);

            return view('filament.components.incompatible-modules-banner', [
                'modules' => array_map(static fn (RejectedModuleDTO $module): array => [
                    'display_name' => $module->displayName !== '' ? $module->displayName : $module->name,
                    'reasons' => $formatter->summary($module->issues),
                ], $rejected),
                'modulesUrl' => ModulesPage::canAccess() ? ModulesPage::getUrl() : null,
            ])->render();
        } catch (Throwable) {
            return '';
        }
    }

    /**
     * Names of the enabled modules whose module.json this host satisfies.
     *
     * @return array<string>
     */
    private function getEnabledModuleNames(): array
    {
        // Return cached value if available
        if ($this->enabledModuleNamesCache !== null) {
            return $this->enabledModuleNamesCache;
        }

        try {
            // Check if database is available
            if (! $this->isDatabaseAvailable()) {
                return $this->enabledModuleNamesCache = [];
            }

            if (! app()->bound(EnabledModulesResolverInterface::class)) {
                return $this->enabledModuleNamesCache = [];
            }

            // Enabled AND compatible: nothing below may require_once an incompatible module
            return $this->enabledModuleNamesCache = app(EnabledModulesResolverInterface::class)->names();
        } catch (Throwable) {
            return $this->enabledModuleNamesCache = [];
        }
    }

    /**
     * Check if the database connection is available.
     */
    private function isDatabaseAvailable(): bool
    {
        try {
            DB::connection()->getPdo();

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Discover and register Filament resources from enabled modules.
     */
    private function discoverModuleResources(Panel $panel): void
    {
        try {
            $modulesPath = config('modules.path', base_path('modules'));

            if (! is_dir($modulesPath)) {
                return;
            }

            // Get list of enabled module names
            $enabledModules = $this->getEnabledModuleNames();

            // If no modules enabled, skip resource discovery
            if ($enabledModules === []) {
                return;
            }

            $resources = [];

            $resourcesPaths = glob($modulesPath.'/*/src/Filament/Resources');
            if ($resourcesPaths === false) {
                return;
            }

            foreach ($resourcesPaths as $resourcesPath) {
                if (! is_dir($resourcesPath)) {
                    continue;
                }

                // Extract module name from path: modules/{module-name}/src/Filament/Resources
                $modulePath = dirname($resourcesPath, 3);
                $moduleName = basename($modulePath);

                // Skip disabled modules
                if (! in_array($moduleName, $enabledModules, true)) {
                    continue;
                }

                try {
                    $studlyName = str_replace('-', '', ucwords($moduleName, '-'));
                    $namespace = "Modules\\{$studlyName}\\Filament\\Resources";

                    // Register SPL autoloader for this module
                    ModuleAutoloader::register("Modules\\{$studlyName}", $modulePath.'/src');

                    // Find all resource files
                    $resourceFiles = glob($resourcesPath.'/*Resource.php');
                    if ($resourceFiles === false) {
                        continue;
                    }

                    foreach ($resourceFiles as $file) {
                        $className = basename($file, '.php');
                        $resourceClass = $namespace.'\\'.$className;

                        // Load the class file
                        require_once $file;

                        if (class_exists($resourceClass)) {
                            $resources[] = $resourceClass;
                        }
                    }
                } catch (Throwable $e) {
                    // Log the error but continue with other modules
                    logger()->warning("[AdminPanelProvider] Failed to discover resources for module: {$moduleName}", [
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            if ($resources !== []) {
                $panel->resources($resources);
            }
        } catch (Throwable $e) {
            // If resource discovery fails completely, log and continue without module resources
            logger()->error('[AdminPanelProvider] Failed to discover module resources', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Discover and collect Filament widgets from enabled modules.
     *
     * @return array<class-string<Widget>>
     */
    private function discoverModuleWidgets(): array
    {
        try {
            $modulesPath = config('modules.path', base_path('modules'));

            if (! is_dir($modulesPath)) {
                return [];
            }

            // Get list of enabled module names
            $enabledModules = $this->getEnabledModuleNames();

            // If no modules enabled, skip widget discovery
            if ($enabledModules === []) {
                return [];
            }

            $widgets = [];

            $moduleDirectories = glob($modulesPath.'/*', GLOB_ONLYDIR);
            if ($moduleDirectories === false) {
                return [];
            }

            foreach ($moduleDirectories as $modulePath) {
                $moduleName = basename($modulePath);

                // Skip disabled modules
                if (! in_array($moduleName, $enabledModules, true)) {
                    continue;
                }

                try {
                    $studlyName = str_replace('-', '', ucwords($moduleName, '-'));

                    // Find the service provider file
                    $providerFile = $modulePath.'/src/'.$studlyName.'ServiceProvider.php';
                    if (! file_exists($providerFile)) {
                        continue;
                    }

                    // Register autoloader and load the provider
                    ModuleAutoloader::register("Modules\\{$studlyName}", $modulePath.'/src');

                    $providerClass = "Modules\\{$studlyName}\\{$studlyName}ServiceProvider";

                    // Load the provider file
                    require_once $providerFile;

                    if (! class_exists($providerClass)) {
                        continue;
                    }

                    /** @var ModuleServiceProvider $provider */
                    $provider = new $providerClass(app());

                    // Check if the provider has registerFilamentWidgets method
                    if (method_exists($provider, 'registerFilamentWidgets')) {
                        $moduleWidgets = $provider->registerFilamentWidgets();
                        $widgets = array_merge($widgets, $moduleWidgets);
                    }
                } catch (Throwable $e) {
                    // Log the error but continue with other modules
                    logger()->warning("[AdminPanelProvider] Failed to discover widgets for module: {$moduleName}", [
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            return $widgets;
        } catch (Throwable $e) {
            // If widget discovery fails completely, log and continue without module widgets
            logger()->error('[AdminPanelProvider] Failed to discover module widgets', [
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * Discover and collect Filament pages from enabled modules.
     *
     * @return array<class-string<Page>>
     */
    private function discoverModulePages(): array
    {
        try {
            $modulesPath = config('modules.path', base_path('modules'));

            if (! is_dir($modulesPath)) {
                return [];
            }

            // Get list of enabled module names
            $enabledModules = $this->getEnabledModuleNames();

            // If no modules enabled, skip page discovery
            if ($enabledModules === []) {
                return [];
            }

            $pages = [];

            $moduleDirectories = glob($modulesPath.'/*', GLOB_ONLYDIR);
            if ($moduleDirectories === false) {
                return [];
            }

            foreach ($moduleDirectories as $modulePath) {
                $moduleName = basename($modulePath);

                // Skip disabled modules
                if (! in_array($moduleName, $enabledModules, true)) {
                    continue;
                }

                try {
                    $studlyName = str_replace('-', '', ucwords($moduleName, '-'));

                    // Find the service provider file
                    $providerFile = $modulePath.'/src/'.$studlyName.'ServiceProvider.php';
                    if (! file_exists($providerFile)) {
                        continue;
                    }

                    // Register autoloader and load the provider
                    ModuleAutoloader::register("Modules\\{$studlyName}", $modulePath.'/src');

                    $providerClass = "Modules\\{$studlyName}\\{$studlyName}ServiceProvider";

                    // Load the provider file
                    require_once $providerFile;

                    if (! class_exists($providerClass)) {
                        continue;
                    }

                    /** @var ModuleServiceProvider $provider */
                    $provider = new $providerClass(app());

                    $modulePages = $provider->registerFilamentPages();
                    $pages = array_merge($pages, $modulePages);
                } catch (Throwable $e) {
                    // Log the error but continue with other modules
                    logger()->warning("[AdminPanelProvider] Failed to discover pages for module: {$moduleName}", [
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            return $pages;
        } catch (Throwable $e) {
            // If page discovery fails completely, log and continue without module pages
            logger()->error('[AdminPanelProvider] Failed to discover module pages', [
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }
}
