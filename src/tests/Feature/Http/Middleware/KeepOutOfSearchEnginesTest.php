<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Middleware;

use App\Application\Services\SettingsServiceInterface;
use App\Http\Middleware\KeepOutOfSearchEngines;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * `X-Robots-Tag` on every answer of a route that is kept out of search engines, also the redirects
 * given before the controller runs (core#1046): Laravel's middleware priority moves `auth` ahead of
 * the route's own middleware, so KeepOutOfSearchEngines is in the priority list ahead of it.
 */
final class KeepOutOfSearchEnginesTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_the_guest_redirect_to_sign_in_carries_the_header(): void
    {
        $this->get(route('profiles.handle-availability', ['handle' => 'ana']))
            ->assertRedirect(route('login'))
            ->assertHeader('X-Robots-Tag', KeepOutOfSearchEngines::VALUE);

        $this->get(route('messages.index'))
            ->assertRedirect(route('login'))
            ->assertHeader('X-Robots-Tag', KeepOutOfSearchEngines::VALUE);
    }

    public function test_the_redirect_to_verify_the_email_carries_the_header(): void
    {
        $settings = app(SettingsServiceInterface::class);
        $settings->set('email_verification_enforced_since', '2026-01-01T00:00:00+00:00');
        $settings->set('auth_email_verification_required', '1');

        $this->actingAs(UserModel::factory()->unverified()->create())
            ->get(route('messages.index'))
            ->assertRedirect(route('verification.notice'))
            ->assertHeader('X-Robots-Tag', KeepOutOfSearchEngines::VALUE);
    }

    public function test_routes_without_it_send_no_header(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertHeaderMissing('X-Robots-Tag');
    }
}
