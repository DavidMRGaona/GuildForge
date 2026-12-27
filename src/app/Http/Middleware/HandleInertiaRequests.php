<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Application\Analytics\Services\UsageFilterRegistryInterface;
use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\Factories\ResponseDTOFactoryInterface;
use App\Application\Footer\DTOs\FooterDTO;
use App\Application\Footer\Services\FooterRendererInterface;
use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Messaging\Services\ConversationReaderInterface;
use App\Application\Messaging\Services\MessagingSettingsServiceInterface;
use App\Application\Modules\Services\EnabledModulesResolverInterface;
use App\Application\Modules\Services\ModulePageRegistryInterface;
use App\Application\Modules\Services\ModuleSlotRegistryInterface;
use App\Application\Navigation\Services\MenuServiceInterface;
use App\Application\Realtime\Services\RealtimeConfigurationInterface;
use App\Application\Seo\Services\SeoMetadataFactoryInterface;
use App\Application\Services\EmailVerificationPolicyInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Application\Services\SiteBrandingServiceInterface;
use App\Application\Services\ThemeSettingsServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Application\Services\VerificationLinkLimiterInterface;
use App\Application\SiteNotifications\Services\SiteNotificationServiceInterface;
use App\Application\Social\SocialNetwork;
use App\Application\WebPush\Services\WebPushConfigurationInterface;
use App\Domain\Modules\Entities\Module;
use App\Domain\Navigation\Enums\MenuLocation;
use App\Domain\Navigation\Repositories\MenuItemRepositoryInterface;
use App\Http\Middleware\Concerns\IdentifiesLivewireRequests;
use App\Infrastructure\Analytics\AnalyticsBrowserConfig;
use App\Infrastructure\Impersonation\ImpersonationContext;
use App\Infrastructure\Messaging\Realtime\MessagingRealtime;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Profiles\Services\OwnProfilePath;
use App\Infrastructure\SiteNotifications\SiteNotificationsRealtimeChannel;
use App\Infrastructure\Social\SocialLinkResolver;
use App\Modules\ModuleLoader;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as IlluminateResponse;
use Illuminate\Support\Facades\Storage;
use Inertia\Middleware;
use Inertia\Support\Header as InertiaHeader;
use Symfony\Component\HttpFoundation\Response;

final class HandleInertiaRequests extends Middleware
{
    use IdentifiesLivewireRequests;

    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('admin', 'admin/*') || $this->isLivewireRequest($request)) {
            return $next($request);
        }

        return $this->withoutAnalyticsOnErrors($this->withUsageFilters(parent::handle($request, $next)));
    }

    /**
     * The filters the page declares for usage analytics (core#944), added to its `analytics` prop once
     * the component is known: only this page's, so the shared prop never carries every list. A page
     * that declares none, or whose answer cannot be read, goes out without them and nothing is sent
     * for its filters.
     */
    private function withUsageFilters(Response $response): Response
    {
        if ($response->getStatusCode() >= 400) {
            return $response;
        }

        try {
            if ($response instanceof JsonResponse && $response->headers->get(InertiaHeader::INERTIA) === 'true') {
                $page = $response->getData(true);
                $page = is_array($page) ? $this->pageWithUsageFilters($page) : null;
                if ($page !== null) {
                    $response->setData($page);
                }

                return $response;
            }

            if ($response instanceof IlluminateResponse && $response->original instanceof View) {
                $page = $response->original->getData()['page'] ?? null;
                $page = is_array($page) ? $this->pageWithUsageFilters($page) : null;
                if ($page !== null) {
                    $response->setContent($response->original->with('page', $page));
                }
            }
        } catch (\Throwable $e) {
            logger()->warning('[HandleInertiaRequests] Usage filters could not be added to a page', [
                'exception' => $e::class,
            ]);
        }

        return $response;
    }

    /**
     * @param  array<mixed>  $page
     * @return array<mixed>|null the page with its filters, null when there is nothing to add
     */
    private function pageWithUsageFilters(array $page): ?array
    {
        $props = $page['props'] ?? null;
        $component = $page['component'] ?? null;
        if (! is_array($props) || ! is_array($props['analytics'] ?? null) || ! is_string($component)) {
            return null;
        }

        $filters = app(UsageFilterRegistryInterface::class)->forPage($component);
        if ($filters === []) {
            return null;
        }

        $page['props']['analytics']['filters'] = $filters;

        return $page;
    }

    /**
     * An Inertia page answered with a status of 400 or more is never measured (core#942): its
     * `analytics` prop is emptied once the status is known, whoever set it (a controller, a
     * middleware inside this one, a module).
     */
    private function withoutAnalyticsOnErrors(Response $response): Response
    {
        if ($response->getStatusCode() < 400) {
            return $response;
        }

        try {
            if ($response instanceof JsonResponse && $response->headers->get(InertiaHeader::INERTIA) === 'true') {
                $page = $response->getData(true);
                if (is_array($page) && is_array($page['props'] ?? null) && ($page['props']['analytics'] ?? null) !== null) {
                    $page['props']['analytics'] = null;
                    $response->setData($page);
                }

                return $response;
            }

            if ($response instanceof IlluminateResponse && $response->original instanceof View) {
                $page = $response->original->getData()['page'] ?? null;
                if (is_array($page) && is_array($page['props'] ?? null) && ($page['props']['analytics'] ?? null) !== null) {
                    $page['props']['analytics'] = null;
                    // The view itself, so the response keeps it as its original (and renders it again)
                    $response->setContent($response->original->with('page', $page));
                }
            }
        } catch (\Throwable $e) {
            // Fails closed: an error page whose prop could not be emptied goes out without a body
            logger()->warning('[HandleInertiaRequests] Analytics could not be removed from an error page', [
                'exception' => $e::class,
            ]);
            $response->setContent('');
        }

        return $response;
    }

    /**
     * The browser tracker's settings (core#942): null while off, excluded, asked not to track or
     * impersonating, and on any failure.
     *
     * @return array<string, mixed>|null
     */
    private function getAnalytics(Request $request): ?array
    {
        try {
            return app(AnalyticsBrowserConfig::class)->forSite($request);
        } catch (\Throwable $e) {
            $this->logDebugError('getAnalytics', $e);

            return null;
        }
    }

    /**
     * Determines the current asset version: the core build plus the enabled modules.
     *
     * The browser reads module translations, the page map and the module bundles only on the
     * first page it loads, so a module installed, enabled, disabled or updated afterwards
     * must change the version: Inertia then answers the next visit with a full reload.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        $core = parent::version($request);
        $modules = $this->enabledModulesFingerprint();

        if ($modules === null) {
            return $core;
        }

        return hash('xxh128', ($core ?? '').'|'.$modules);
    }

    /**
     * Name and version of every enabled module, in a stable order; null without modules or
     * when they cannot be read (the version then follows the core build alone).
     */
    private function enabledModulesFingerprint(): ?string
    {
        try {
            $modules = array_map(
                static fn (Module $module): string => $module->name()->value.'@'.$module->version()->value(),
                app(EnabledModulesResolverInterface::class)->modules(),
            );
        } catch (\Throwable $e) {
            logger()->warning('[HandleInertiaRequests] Enabled modules unreadable for the asset version', [
                'exception' => $e::class,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        if ($modules === []) {
            return null;
        }

        sort($modules);

        return implode(',', $modules);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'appName' => fn (): string => app(SiteBrandingServiceInterface::class)->siteName(),
            'appDescription' => config('app.description'),
            'siteLogoLight' => fn () => $this->getSiteLogo('site_logo_light'),
            'siteLogoDark' => fn () => $this->getSiteLogo('site_logo_dark'),
            'favicons' => $this->getFavicons(...),
            'theme' => $this->getThemeSettings(...),
            'auth' => [
                'user' => fn () => $this->getAuthUser($request),
            ],
            // Unread notices of the bell (core#491); the bell refreshes it on its own afterwards
            'siteNotifications' => fn (): ?array => $this->getSiteNotifications($request),
            // Where the browser opens the WebSocket (core#493); null without real time or session
            'realtime' => fn (): ?array => $this->getRealtimeConfig($request),
            'webPush' => fn (): ?array => $this->getWebPushConfig($request),
            // Usage analytics (core#942): null while off, excluded, asked not to track or impersonating
            'analytics' => fn (): ?array => $this->getAnalytics($request),
            // Unread private conversations for the header's envelope (core#902); null hides it
            'messaging' => fn (): ?array => $this->getMessaging($request),
            // Whether an enabled module is the cookie consent provider (core#700); lets the browser tell «no banner» from «not loaded yet»
            'cookieConsentModule' => $this->hasCookieConsentModule(...),
            // Whom the administrator is viewing the site as (core#580); null outside an impersonation
            'impersonation' => fn (): ?array => $this->getImpersonation($request),
            'authSettings' => $this->getAuthSettings(...),
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                'warning' => fn () => $request->session()->get('warning'),
                'info' => fn () => $request->session()->get('info'),
            ],
            'moduleSlots' => $this->getModuleSlots(...),
            'modulePages' => $this->getModulePages(...),
            'coreLayoutPagePrefixes' => $this->getCoreLayoutPagePrefixes(...),
            'moduleTranslations' => $this->getModuleTranslations(...),
            'cloudinary' => $this->getCloudinaryConfig(...),
            'navigation' => fn () => $this->getNavigation($request),
            // The configurable footer (core#697); null keeps the fixed footer, as without a layout
            'footer' => fn (): ?array => $this->getFooter($request),
            'socialLinks' => $this->getSocialLinks(...),
            // Site-wide defaults; a page's own `seo` prop overrides this one
            'seo' => fn (): array => app(SeoMetadataFactoryInterface::class)->forSite()->toArray(),
        ];
    }

    /**
     * Whether an enabled module declares itself the cookie consent provider (core#700).
     */
    private function hasCookieConsentModule(): bool
    {
        try {
            if (! app()->bound(ModuleLoader::class)) {
                return false;
            }

            foreach (app(ModuleLoader::class)->getLoadedProviders() as $provider) {
                // Per provider: one that throws must not hide another that declares true
                try {
                    if ($provider->providesCookieConsent()) {
                        return true;
                    }
                } catch (\Throwable $e) {
                    $this->logDebugError('hasCookieConsentModule', $e);
                }
            }
        } catch (\Throwable $e) {
            $this->logDebugError('hasCookieConsentModule', $e);
        }

        return false;
    }

    /**
     * Cloudinary delivery settings for building image URLs in the browser.
     *
     * Resolved at runtime rather than inlined at build time: module assets are
     * compiled by CI into a distributable package that cannot know which
     * installation will run it.
     *
     * @return array{cloudName: string, prefix: string}
     */
    private function getCloudinaryConfig(): array
    {
        return [
            'cloudName' => (string) config('cloudinary.cloud_name', ''),
            'prefix' => (string) config('cloudinary.prefix', ''),
        ];
    }

    private function getSiteLogo(string $key): string
    {
        $defaultLogos = [
            'site_logo_light' => '/images/defaults/logo-light.png',
            'site_logo_dark' => '/images/defaults/logo-dark.png',
        ];

        try {
            $settingsService = app(SettingsServiceInterface::class);
            $logoPath = (string) $settingsService->get($key, '');

            if ($logoPath === '') {
                return $defaultLogos[$key] ?? '';
            }

            return Storage::disk('images')->url($logoPath);
        } catch (\Throwable $e) {
            $this->logDebugError('getSiteLogo', $e);

            return $defaultLogos[$key] ?? '';
        }
    }

    /**
     * Get favicon URLs for frontend.
     *
     * Returns custom favicon URLs if configured, or null for defaults.
     *
     * @return array{light: string|null, dark: string|null}
     */
    private function getFavicons(): array
    {
        try {
            return app(SiteBrandingServiceInterface::class)->customFavicons();
        } catch (\Throwable $e) {
            $this->logDebugError('getFavicons', $e);

            return [
                'light' => null,
                'dark' => null,
            ];
        }
    }

    /**
     * Get theme settings for frontend.
     *
     * @return array{
     *     cssVariables: string,
     *     darkModeDefault: bool,
     *     darkModeToggleVisible: bool,
     *     fontHeading: string,
     *     fontBody: string
     * }
     */
    private function getThemeSettings(): array
    {
        try {
            $themeService = app(ThemeSettingsServiceInterface::class);
            $settings = $themeService->getThemeSettings();

            return [
                'cssVariables' => $themeService->getCssVariables(),
                'darkModeDefault' => $settings->darkModeDefault,
                'darkModeToggleVisible' => $settings->darkModeToggleVisible,
                'fontHeading' => $settings->fontHeading,
                'fontBody' => $settings->fontBody,
            ];
        } catch (\Throwable $e) {
            $this->logDebugError('getThemeSettings', $e);

            // Return safe defaults if service fails
            return [
                'cssVariables' => '',
                'darkModeDefault' => false,
                'darkModeToggleVisible' => true,
                'fontHeading' => 'Inter',
                'fontBody' => 'Inter',
            ];
        }
    }

    /**
     * The bell's counters (core#491) for a signed-in account: what is still unread and what is new
     * since the person last looked (core#800, the bell's number), and the real-time channel.
     *
     * @return array{unread: int, unseen: int, channel: string|null}|null
     */
    private function getSiteNotifications(Request $request): ?array
    {
        $user = $request->user();

        if (! $user instanceof UserModel) {
            return null;
        }

        try {
            $notices = app(SiteNotificationServiceInterface::class);

            return [
                'unread' => $notices->unreadCount($user),
                // The bell's number and the tab title's (core#800)
                'unseen' => $notices->unseenCount($user),
                // The bell listens here when real time is on; it polls otherwise
                'channel' => app(RealtimeConfigurationInterface::class)->enabled()
                    ? SiteNotificationsRealtimeChannel::for((string) $user->id)
                    : null,
            ];
        } catch (\Throwable $e) {
            // The bell is not worth a broken page
            $this->logDebugError('getSiteNotifications', $e);

            return null;
        }
    }

    /**
     * The header's envelope (core#902): conversations with messages of others still unread. Null for
     * guests, accounts that must verify their email, while impersonating (nothing of private messages
     * is seen then), when it fails, and while the site keeps free conversations off and the account
     * reads none (an envelope leading to an empty inbox would only confuse). `channel` is the
     * account's inbox channel while real time is on (core#907), null otherwise.
     *
     * @return array{unread: int, channel: string|null}|null
     */
    private function getMessaging(Request $request): ?array
    {
        $user = $request->user();
        if (! $user instanceof UserModel) {
            return null;
        }

        try {
            if (app(ImpersonationContextInterface::class)->isActive()
                || app(EmailVerificationPolicyInterface::class)->mustVerify($user)) {
                return null;
            }

            $reader = app(ConversationReaderInterface::class);
            if (! app(MessagingSettingsServiceInterface::class)->openTo()->allowsFreeConversations() && ! $reader->readsAny($user)) {
                return null;
            }

            return [
                'unread' => $reader->unreadCount($user),
                // The account's inbox channel while real time is on (core#907)
                'channel' => app(MessagingRealtime::class)->inboxChannel((string) $user->id),
            ];
        } catch (\Throwable $e) {
            logger()->warning('[HandleInertiaRequests::getMessaging] Unread messages unavailable', ['exception' => $e::class]);

            return null;
        }
    }

    /**
     * The VAPID public key browsers subscribe with (core#803), for signed-in accounts while push is
     * on. Never while impersonating: nobody subscribes a browser for someone else.
     *
     * @return array{publicKey: string}|null
     */
    private function getWebPushConfig(Request $request): ?array
    {
        if (! $request->user() instanceof UserModel) {
            return null;
        }

        try {
            if (app(ImpersonationContextInterface::class)->isActive()) {
                return null;
            }

            $publicKey = app(WebPushConfigurationInterface::class)->publicKey();

            return $publicKey === null ? null : ['publicKey' => $publicKey];
        } catch (\Throwable $e) {
            $this->logDebugError('getWebPushConfig', $e);

            return null;
        }
    }

    /**
     * What the browser needs to connect to the real-time server: the public key, host, port and
     * the endpoint that signs private subscriptions. Only for signed-in accounts (guests have no
     * private channel to listen to) and read at runtime, like Cloudinary's settings.
     *
     * @return array{key: string, host: string, port: int, tls: bool, authEndpoint: string}|null
     */
    private function getRealtimeConfig(Request $request): ?array
    {
        if (! $request->user() instanceof UserModel) {
            return null;
        }

        try {
            return app(RealtimeConfigurationInterface::class)->client()?->toArray(route('realtime.auth', absolute: false));
        } catch (\Throwable $e) {
            // Without it the page polls, as it does when real time is off
            $this->logDebugError('getRealtimeConfig', $e);

            return null;
        }
    }

    /**
     * Who the administrator is viewing the site as, or null when no impersonation is active.
     *
     * The notice is a message for the administrator flashed by the previous request (a refused
     * submission, the panel closed to the account), shown by the band on any page.
     *
     * @return array{targetName: string|null, mode: string, notice: string|null, viewedRoles: list<string>|null}|null
     */
    private function getImpersonation(Request $request): ?array
    {
        try {
            $context = app(ImpersonationContextInterface::class);
            $target = $context->target();
            $mode = $context->mode();

            if (! $context->isActive() || $target === null || $mode === null) {
                return null;
            }

            // Only what the band shows: never anything about the administrator
            return [
                'targetName' => app(ResponseDTOFactoryInterface::class)->createUserDTO($target)->displayName,
                'mode' => $mode->value,
                'notice' => $this->impersonationNotice($request),
                // Role display names in a role view (the account is a throwaway); null for an account
                'viewedRoles' => app(ImpersonationContext::class)->viewedRoleNames(),
            ];
        } catch (\Throwable $e) {
            $this->logDebugError('getImpersonation', $e);

            return null;
        }
    }

    private function impersonationNotice(Request $request): ?string
    {
        $notice = $request->session()->get(ApplyImpersonation::NOTICE_FLASH);

        return is_string($notice) && $notice !== '' ? $notice : null;
    }

    /**
     * Get the authenticated user as a DTO.
     *
     * @return array<string, mixed>|null
     */
    private function getAuthUser(Request $request): ?array
    {
        $user = $request->user();

        if ($user === null) {
            return null;
        }

        try {
            $factory = app(ResponseDTOFactoryInterface::class);
            $userDTO = $factory->createUserDTO($user);

            // Get roles and permissions from authorization service
            $authService = app(AuthorizationServiceInterface::class);
            $roles = $authService->getRoles($user);
            $permissions = $authService->getPermissions($user);

            return [
                'id' => $userDTO->id,
                'name' => $userDTO->name,
                'displayName' => $userDTO->displayName,
                'email' => $userDTO->email,
                'avatarPublicId' => $userDTO->avatarPublicId,
                'emailVerified' => $userDTO->emailVerified,
                // The same decision EnsureEmailIsVerifiedWhenRequired applies on the server
                'mustVerifyEmail' => $this->mustVerifyEmail($user, $userDTO->emailVerified),
                // Where a verification link goes: a pending address replaces the current one
                'verificationEmail' => $userDTO->pendingEmail ?? $userDTO->email,
                // Seconds until another verification link may be asked for (core#1032); null when verified
                'verificationLinkAvailableIn' => $this->verificationLinkAvailableIn($userDTO->id, $userDTO->emailVerified),
                // Where the person's own public profile is (core#745); null when the account has none
                'publicProfilePath' => $this->publicProfilePath($user),
                'createdAt' => app(TimezoneServiceInterface::class)->iso($userDTO->createdAt),
                // Roles and permissions come from the user_role pivot
                'roles' => $roles,
                'permissions' => $permissions,
            ];
        } catch (\Throwable $e) {
            $this->logDebugError('getAuthUser', $e);

            return null;
        }
    }

    /**
     * Whether the interface must treat the account as blocked until it verifies its email
     * (banner in DefaultLayout, disabled forms in modules).
     *
     * Only the interface depends on this: the server enforces the rule on its own. If the policy
     * fails, an unverified account is told to verify (its forms would most likely be rejected)
     * and a verified one never is, since the policy can never require it to verify.
     */
    private function mustVerifyEmail(object $user, bool $emailVerified): bool
    {
        try {
            return app(EmailVerificationPolicyInterface::class)->mustVerify($user);
        } catch (\Throwable $e) {
            logger()->warning('[HandleInertiaRequests::mustVerifyEmail] '.$e->getMessage(), [
                'exception' => $e::class,
            ]);

            return ! $emailVerified;
        }
    }

    /**
     * How long the banner and the notice page keep «Reenviar enlace» disabled. Null when there is
     * nothing to verify, or when the limits cannot be read (the button stays enabled and the
     * resend itself refuses if it must).
     */
    private function verificationLinkAvailableIn(string $userId, bool $emailVerified): ?int
    {
        if ($emailVerified) {
            return null;
        }

        try {
            return app(VerificationLinkLimiterInterface::class)->secondsUntilAvailable($userId);
        } catch (\Throwable $e) {
            logger()->warning('[HandleInertiaRequests::verificationLinkAvailableIn] The verification link limits could not be read', [
                'exception' => $e::class,
            ]);

            return null;
        }
    }

    /**
     * The path of the signed-in account's own public profile, for the user menu and the account settings.
     * Never worth losing the whole user over: if it cannot be worked out there is simply no link.
     */
    private function publicProfilePath(Authenticatable $user): ?string
    {
        try {
            return app(OwnProfilePath::class)->for($user);
        } catch (\Throwable $e) {
            logger()->warning('[HandleInertiaRequests::publicProfilePath] '.$e->getMessage(), [
                'exception' => $e::class,
            ]);

            return null;
        }
    }

    /**
     * Get authentication settings for frontend.
     *
     * @return array{registrationEnabled: bool, loginEnabled: bool, emailVerificationRequired: bool}
     */
    private function getAuthSettings(): array
    {
        try {
            $settingsService = app(SettingsServiceInterface::class);

            return [
                'registrationEnabled' => $settingsService->isRegistrationEnabled(),
                'loginEnabled' => $settingsService->isLoginEnabled(),
                'emailVerificationRequired' => $settingsService->isEmailVerificationRequired(),
            ];
        } catch (\Throwable $e) {
            $this->logDebugError('getAuthSettings', $e);

            // Return safe defaults if service fails
            return [
                'registrationEnabled' => true,
                'loginEnabled' => true,
                'emailVerificationRequired' => false,
            ];
        }
    }

    /**
     * Get module slots for frontend.
     *
     * @return array<string, array<array<string, mixed>>>
     */
    private function getModuleSlots(): array
    {
        try {
            $slotRegistry = app(ModuleSlotRegistryInterface::class);

            return $slotRegistry->toInertiaPayload();
        } catch (\Throwable $e) {
            $this->logDebugError('getModuleSlots', $e);

            return [];
        }
    }

    /**
     * Module page prefixes rendered inside the core layout (see PagePrefixDTO::$usesCoreLayout).
     *
     * @return list<string>
     */
    private function getCoreLayoutPagePrefixes(): array
    {
        try {
            return app(ModulePageRegistryInterface::class)->coreLayoutPrefixes();
        } catch (\Throwable $e) {
            $this->logDebugError('getCoreLayoutPagePrefixes', $e);

            return [];
        }
    }

    /**
     * Get module page prefixes for frontend page resolution.
     *
     * @return array<string, string>
     */
    private function getModulePages(): array
    {
        try {
            $pageRegistry = app(ModulePageRegistryInterface::class);

            return $pageRegistry->toInertiaPayload();
        } catch (\Throwable $e) {
            $this->logDebugError('getModulePages', $e);

            return [];
        }
    }

    /**
     * Get module translations for frontend i18n.
     *
     * Loads translations from module JS locale files and shares them with the frontend.
     * This enables runtime translation loading for modules installed after the build.
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function getModuleTranslations(): array
    {
        try {
            if (! app()->bound(ModuleLoader::class)) {
                return [];
            }

            $loader = app(ModuleLoader::class);
            $translations = [];

            foreach ($loader->getLoadedProviders() as $moduleName => $provider) {
                $modulePath = $provider->getModulePath();
                $localesPath = $modulePath.'/resources/js/locales';

                if (! is_dir($localesPath)) {
                    continue;
                }

                foreach (['es', 'en'] as $locale) {
                    $localeFile = $localesPath.'/'.$locale.'.ts';

                    if (! file_exists($localeFile)) {
                        continue;
                    }

                    $content = $this->parseTypeScriptLocaleFile($localeFile);

                    if ($content !== null) {
                        $translations[$moduleName][$locale] = $content;
                    }
                }
            }

            return $translations;
        } catch (\Throwable $e) {
            $this->logDebugError('getModuleTranslations', $e);

            return [];
        }
    }

    /**
     * Parse a TypeScript locale file and extract its default export.
     *
     * Uses placeholder-based extraction to safely convert TS object literals to JSON
     * without corrupting string values that contain colons, URLs, or time formats.
     *
     * @return array<string, mixed>|null
     */
    private function parseTypeScriptLocaleFile(string $filePath): ?array
    {
        if (! file_exists($filePath)) {
            return null;
        }

        $content = file_get_contents($filePath);

        if ($content === false) {
            return null;
        }

        // Find the default export object
        if (! preg_match('/export\s+default\s+(\{[\s\S]*\})\s*;?\s*$/m', $content, $matches)) {
            return null;
        }

        $objectContent = $matches[1];

        // 1. Extract all string literals, replacing with placeholders
        $strings = [];
        $sanitized = $this->extractStringLiterals($objectContent, $strings);

        // 2. Quote unquoted keys (safe — no string content to corrupt)
        $json = preg_replace('/(\s*)([a-zA-Z_][a-zA-Z0-9_]*)\s*:/', '$1"$2":', $sanitized);

        // 3. Remove trailing commas before } or ]
        if ($json !== null) {
            $json = preg_replace('/,(\s*[\}\]])/', '$1', $json);
        }

        if ($json === null) {
            return null;
        }

        // 4. Restore placeholders as JSON-safe double-quoted strings
        $json = $this->restoreStringLiterals($json, $strings);

        $decoded = json_decode($json, true);

        if (! is_array($decoded)) {
            logger()->warning("[HandleInertiaRequests] Failed to parse locale file: {$filePath}", [
                'json_error' => json_last_error_msg(),
            ]);

            return null;
        }

        return $decoded;
    }

    /**
     * Extract all string literals from content, replacing them with placeholders.
     *
     * Iterates character-by-character to correctly handle both single and double-quoted
     * strings, escape sequences, and strips // line comments.
     *
     * @param  array<int, string>  $strings  Collected string values (without quotes)
     */
    private function extractStringLiterals(string $content, array &$strings): string
    {
        $result = '';
        $length = strlen($content);
        $index = 0;

        while ($index < $length) {
            $char = $content[$index];

            // Strip // line comments (outside strings)
            if ($char === '/' && $index + 1 < $length && $content[$index + 1] === '/') {
                // Skip until end of line
                while ($index < $length && $content[$index] !== "\n") {
                    $index++;
                }

                continue;
            }

            // Start of a string literal
            if ($char === "'" || $char === '"') {
                $quote = $char;
                $stringContent = '';
                $index++; // skip opening quote

                while ($index < $length && $content[$index] !== $quote) {
                    if ($content[$index] === '\\' && $index + 1 < $length) {
                        // Keep escape sequence as-is for now
                        $stringContent .= $content[$index].$content[$index + 1];
                        $index += 2;
                    } else {
                        $stringContent .= $content[$index];
                        $index++;
                    }
                }

                $index++; // skip closing quote

                $placeholderIndex = count($strings);
                $strings[] = $stringContent;
                $result .= '__PLACEHOLDER_'.$placeholderIndex.'__';
            } else {
                $result .= $char;
                $index++;
            }
        }

        return $result;
    }

    /**
     * Restore string placeholders with properly JSON-encoded double-quoted strings.
     *
     * Converts extracted string content to valid JSON strings by escaping double quotes
     * and unescaping single-quote escapes that are unnecessary in double-quoted context.
     *
     * @param  array<int, string>  $strings  Previously extracted string values
     */
    private function restoreStringLiterals(string $json, array $strings): string
    {
        foreach ($strings as $i => $value) {
            // Unescape \' (valid in JS single-quoted strings, not needed in JSON double-quoted)
            $value = str_replace("\\'", "'", $value);
            // Escape " for JSON double-quoted strings
            $value = str_replace('"', '\\"', $value);

            $json = str_replace('__PLACEHOLDER_'.$i.'__', '"'.$value.'"', $json);
        }

        return $json;
    }

    /**
     * Get social media links for frontend (footer, etc.): the ones with a valid address that are shown on the site.
     *
     * @return array<string, string>
     */
    private function getSocialLinks(): array
    {
        try {
            return app(SocialLinkResolver::class)->publicAddresses();
        } catch (\Throwable $e) {
            $this->logDebugError('getSocialLinks', $e);

            return array_fill_keys(array_column(SocialNetwork::cases(), 'value'), '');
        }
    }

    /**
     * Get navigation menus for frontend.
     *
     * `hasOwnFooterMenu` is false only on a site that keeps no link for the fixed footer, not even one turned
     * off: then, and only then, the footer puts links of its own (core#1397).
     *
     * @return array{header: array<array<string, mixed>>, footer: array<array<string, mixed>>, hasOwnFooterMenu: bool}
     */
    private function getNavigation(Request $request): array
    {
        try {
            $menuService = app(MenuServiceInterface::class);
            $user = $request->user();

            $headerItems = $menuService->getHeaderMenu($user);
            // The configurable footer draws its own menus (core#697): the fixed footer's is not needed then
            $isConfigured = app(FooterRendererInterface::class)->forUser($user) instanceof FooterDTO;
            $footerItems = $isConfigured ? [] : $menuService->getFooterMenu($user);

            return [
                'header' => array_map(fn ($item) => $item->toArray(), $headerItems),
                'footer' => array_map(fn ($item) => $item->toArray(), $footerItems),
                'hasOwnFooterMenu' => $isConfigured
                    || $footerItems !== []
                    || $this->keepsFooterLinks(),
            ];
        } catch (\Throwable $e) {
            $this->logDebugError('getNavigation', $e);

            return [
                'header' => [],
                'footer' => [],
                // Not known: nothing is put in its place
                'hasOwnFooterMenu' => true,
            ];
        }
    }

    /**
     * Whether the site keeps any link for the fixed footer, turned off or not. A failure here alone never costs the
     * menus already read, and counts as yes: not known, nothing is put in their place.
     */
    private function keepsFooterLinks(): bool
    {
        try {
            return app(MenuItemRepositoryInterface::class)->findByLocation(MenuLocation::Footer) !== [];
        } catch (\Throwable $e) {
            $this->logDebugError('keepsFooterLinks', $e);

            return true;
        }
    }

    /**
     * The configurable footer resolved for this person, or null for the fixed footer.
     *
     * @return array<string, mixed>|null
     */
    private function getFooter(Request $request): ?array
    {
        try {
            return app(FooterRendererInterface::class)->forUser($request->user())?->toArray();
        } catch (\Throwable $e) {
            $this->logDebugError('getFooter', $e);

            return null;
        }
    }

    /**
     * Log an error in debug mode for troubleshooting.
     */
    private function logDebugError(string $method, \Throwable $e): void
    {
        if (config('app.debug')) {
            logger()->debug("[HandleInertiaRequests::{$method}] {$e->getMessage()}", [
                'exception' => $e::class,
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
        }
    }
}
