<?php

declare(strict_types=1);

namespace Tests\Feature\Cookies;

use App\Application\Cookies\DTOs\DeclaredCookieDTO;
use App\Application\Cookies\Services\CookieDeclarationRegistryInterface;
use App\Application\TwoFactor\Services\TwoFactorSessionSealInterface;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\TwoFactor\TwoFactorSessionSeal;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Cookie as SymfonyCookie;
use Tests\TestCase;

/**
 * What the core declares is what the browser gets: names and lifetimes are checked against the
 * cookies Laravel and the core really set (core#1307).
 */
final class CoreCookieDeclarationsTest extends TestCase
{
    use LazilyRefreshDatabase;

    #[Test]
    public function the_core_declares_its_four_cookies_as_necessary(): void
    {
        config(['session.cookie' => 'my-guild-session']);

        $declared = $this->declared();

        $this->assertSame(
            ['my-guild-session', 'XSRF-TOKEN', 'remember_web_*', 'two_factor_remember'],
            array_keys($declared),
        );

        foreach ($declared as $cookie) {
            $this->assertSame('necessary', $cookie->categorySlug);
            $this->assertNotSame('', $cookie->purpose);
        }
    }

    #[Test]
    public function the_session_and_the_form_token_last_what_the_configuration_says(): void
    {
        config(['session.lifetime' => 90]);
        $declared = $this->declared();
        $this->assertSame('90 minutos desde la última visita', $declared[config('session.cookie')]->duration);
        $this->assertSame('90 minutos desde la última visita', $declared['XSRF-TOKEN']->duration);

        config(['session.lifetime' => 60]);
        $this->assertSame('1 hora desde la última visita', $this->declared()['XSRF-TOKEN']->duration);

        config(['session.lifetime' => 10080]);
        $this->assertSame('7 días desde la última visita', $this->declared()['XSRF-TOKEN']->duration);
    }

    #[Test]
    public function a_session_that_ends_with_the_browser_says_so_and_the_form_token_does_not(): void
    {
        config(['session.lifetime' => 120, 'session.expire_on_close' => true]);

        $declared = $this->declared();

        // Laravel gives XSRF-TOKEN its lifetime whatever expire_on_close says
        $this->assertSame('Hasta que cierre el navegador', $declared[config('session.cookie')]->duration);
        $this->assertSame('2 horas desde la última visita', $declared['XSRF-TOKEN']->duration);
    }

    #[Test]
    public function the_cookies_of_a_page_are_the_declared_ones_with_their_lifetime(): void
    {
        config(['session.driver' => 'file', 'session.lifetime' => 120]);

        $cookies = collect($this->get(route('login'))->headers->getCookies())
            ->mapWithKeys(fn (SymfonyCookie $cookie): array => [$cookie->getName() => $cookie->getMaxAge()]);

        $this->assertEqualsCanonicalizing([config('session.cookie'), 'XSRF-TOKEN'], $cookies->keys()->all());

        foreach ($cookies as $name => $seconds) {
            $this->assertEqualsWithDelta(120 * 60, $seconds, 5, (string) $name);
        }
    }

    #[Test]
    public function remember_me_lasts_the_days_the_core_declares(): void
    {
        $user = UserModel::factory()->create();
        Auth::guard('web')->login($user, true);

        $recaller = Cookie::queued(Auth::guard('web')->getRecallerName());

        $this->assertInstanceOf(SymfonyCookie::class, $recaller);
        $this->assertStringStartsWith('remember_web_', $recaller->getName());
        $this->assertEqualsWithDelta(400 * 86400, $recaller->getMaxAge(), 5);
        $this->assertSame('400 días', $this->declared()['remember_web_*']->duration);
    }

    #[Test]
    public function remember_me_follows_the_duration_the_guard_is_configured_with(): void
    {
        config(['auth.guards.web.remember' => 43200]);

        $this->assertSame('30 días', $this->declared()['remember_web_*']->duration);
    }

    #[Test]
    public function the_two_factor_cookie_lasts_the_days_the_core_declares(): void
    {
        $user = UserModel::factory()->create(['remember_token' => 'token']);
        $user->forceFill(['session_seal' => str_repeat('a', TwoFactorSessionSeal::LENGTH)])->save();
        $this->app->make(TwoFactorSessionSealInterface::class)->rememberAfterChallenge((string) $user->id);

        $cookie = Cookie::queued(TwoFactorSessionSeal::REMEMBER_COOKIE);

        $this->assertInstanceOf(SymfonyCookie::class, $cookie);
        $this->assertEqualsWithDelta(400 * 86400, $cookie->getMaxAge(), 5);
        $this->assertSame('400 días', $this->declared()['two_factor_remember']->duration);
    }

    /**
     * @return array<string, DeclaredCookieDTO>
     */
    private function declared(): array
    {
        // The declaration runs when the registry is resolved: afresh, so it reads the configuration of the test
        $this->app->forgetInstance(CookieDeclarationRegistryInterface::class);
        $byName = [];

        foreach ($this->app->make(CookieDeclarationRegistryInterface::class)->all() as $cookie) {
            $byName[$cookie->name] = $cookie;
        }

        return $byName;
    }
}
