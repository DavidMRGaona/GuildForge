<?php

declare(strict_types=1);

namespace App\Infrastructure\Cookies;

use App\Application\Cookies\DTOs\DeclaredCookieDTO;
use App\Application\Cookies\Services\CookieDeclarationRegistryInterface;
use App\Application\Services\SiteBrandingServiceInterface;
use App\Infrastructure\TwoFactor\TwoFactorSessionSeal;

/**
 * The cookies the core sets itself, declared like any module's (core#1307). Names and lifetimes come from
 * the configuration and the code that sets them; CoreCookieDeclarationsTest checks them against the cookies
 * a browser really gets.
 */
final readonly class CoreCookies
{
    /** The consent category of what the site needs to work */
    public const string CATEGORY = 'necessary';

    /** SessionGuard::$rememberDuration, when the guard sets no `remember` of its own (400 days) */
    private const int REMEMBER_MINUTES = 576000;

    public function __construct(
        private SiteBrandingServiceInterface $branding,
    ) {}

    public function declareIn(CookieDeclarationRegistryInterface $registry): void
    {
        $guard = (string) config('auth.defaults.guard', 'web');
        $lifetime = (int) config('session.lifetime');
        $sinceLastVisit = (string) __('cookies.duration.since_last_visit', ['time' => $this->time($lifetime)]);

        $registry->declare($this->cookie(
            (string) config('session.cookie'),
            'session',
            config('session.expire_on_close') ? (string) __('cookies.duration.browser_closed') : $sinceLastVisit,
        ));
        // Its lifetime never follows expire_on_close (PreventRequestForgery::newCookie())
        $registry->declare($this->cookie('XSRF-TOKEN', 'csrf', $sinceLastVisit));
        $registry->declare($this->cookie(
            'remember_'.$guard.'_*',
            'remember',
            $this->time((int) (config('auth.guards.'.$guard.'.remember') ?? self::REMEMBER_MINUTES)),
        ));
        $registry->declare($this->cookie(
            TwoFactorSessionSeal::REMEMBER_COOKIE,
            'two_factor_remember',
            $this->time(TwoFactorSessionSeal::REMEMBER_MINUTES),
        ));
    }

    private function cookie(string $name, string $purpose, string $duration): DeclaredCookieDTO
    {
        return new DeclaredCookieDTO(
            name: $name,
            categorySlug: self::CATEGORY,
            provider: $this->branding->siteName(),
            purpose: (string) __('cookies.core.'.$purpose),
            duration: $duration,
        );
    }

    /**
     * The largest unit that says it exactly: «400 días», «2 horas», «90 minutos».
     */
    private function time(int $minutes): string
    {
        [$unit, $amount] = match (true) {
            $minutes >= 1440 && $minutes % 1440 === 0 => ['days', intdiv($minutes, 1440)],
            $minutes >= 60 && $minutes % 60 === 0 => ['hours', intdiv($minutes, 60)],
            default => ['minutes', $minutes],
        };

        return trans_choice('cookies.duration.'.$unit, $amount, ['count' => $amount]);
    }
}
