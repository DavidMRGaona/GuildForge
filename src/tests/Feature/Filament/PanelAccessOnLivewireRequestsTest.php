<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Application\Impersonation\Services\ImpersonationServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Filament\Auth\PanelLogin;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\KnowledgeBasePage;
use App\Http\Middleware\RedirectImpersonatedAccountWithoutPanelAccess;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Livewire\GlobalSearch;
use Filament\Livewire\Notifications;
use Filament\Livewire\Sidebar;
use Filament\Livewire\Topbar;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Component;
use Livewire\Livewire;
use Livewire\Mechanisms\PersistentMiddleware\PersistentMiddleware;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Authorization\ManagesTwoFactorRoles;
use Tests\Support\Filament\AdminPanel;
use Tests\Support\Filament\SendsLivewireRequests;
use Tests\TestCase;

/**
 * Who may open the panel is asked again on every Livewire request (core#1375), and whoever is refused with a page open
 * is told so there: never sent elsewhere, which would lose what they wrote.
 */
final class PanelAccessOnLivewireRequestsTest extends TestCase
{
    use LazilyRefreshDatabase;
    use ManagesTwoFactorRoles;
    use SendsLivewireRequests;

    /** Panel middleware that neither Livewire repeats nor its own route runs, with what stands in for it */
    private const array COVERED_OTHERWISE = [
        // AuthenticatePanel refuses the account there, with the notice of the open page
        RedirectImpersonatedAccountWithoutPanelAccess::class,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeaders(['User-Agent' => 'Mozilla/5.0']);
    }

    /**
     * @param  class-string<Component>  $component
     */
    #[DataProvider('components')]
    public function test_a_page_left_open_asks_who_may_open_the_panel(string $url, string $component): void
    {
        $this->roleRequiringTwoFactor('tesoreria', ['admin.access']);
        $admin = UserModel::factory()->admin()->create();
        $this->actingAs($admin);
        $snapshot = $this->snapshot($url, $component);

        $this->update($snapshot, [])->assertOk();

        $this->signOut();
        $this->update($snapshot, [])->assertUnauthorized();

        $this->actingAs(UserModel::factory()->create());
        $this->update($snapshot, [])->assertForbidden();

        // Kept out only because a role that requires two-factor authentication is paused
        $this->actingAs($this->accountHolding(['tesoreria']));
        $this->update($snapshot, [])->assertForbidden();
    }

    /**
     * @return iterable<string, array{string, class-string<Component>}>
     */
    public static function components(): iterable
    {
        yield 'the dashboard' => ['/admin', Dashboard::class];
        yield 'the help' => ['/admin/ayuda', KnowledgeBasePage::class];
        yield 'the top bar' => ['/admin/ayuda', Topbar::class];
        yield 'the menu' => ['/admin/ayuda', Sidebar::class];
        yield 'the search' => ['/admin/ayuda', GlobalSearch::class];
    }

    /** The notice that explains a refusal is drawn with a request of its own */
    public function test_the_notice_that_explains_a_refusal_can_still_be_drawn(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        $notices = $this->snapshot('/admin/ayuda', Notifications::class);

        // What the browser sends when a request is refused (Filament's error-notifications.js)
        $notice = [
            'id' => 'f47ac10b-58cc-4372-a567-0e02b2c3d479',
            'title' => 'The session has expired',
            'body' => 'What you wrote is still here',
            'status' => 'danger',
        ];

        $this->signOut();
        $this->assertDrawn($notices, $notice);

        $this->actingAs(UserModel::factory()->create());
        $this->assertDrawn($notices, $notice);
    }

    public function test_the_notices_open_the_way_to_nothing_else(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        $notices = ['snapshot' => $this->snapshot('/admin/ayuda', Notifications::class), 'updates' => [], 'calls' => []];
        $topbar = ['snapshot' => $this->snapshot('/admin/ayuda', Topbar::class), 'updates' => [], 'calls' => []];

        $this->signOut();
        $this->sendComponents([$notices, $topbar])->assertUnauthorized();
        $this->sendComponents([$topbar, $notices])->assertUnauthorized();
    }

    public function test_the_sign_in_page_needs_no_access(): void
    {
        $admin = UserModel::factory()->admin()->create(['password' => 'correct horse battery staple']);
        $snapshot = $this->snapshot('/admin/login', PanelLogin::class);

        $answer = $this->update($snapshot, ['data.email' => $admin->email, 'data.password' => 'correct horse battery staple'], 'authenticate')->assertOk();

        $this->assertAuthenticatedAs($admin);
        $this->assertNotNull($answer->json('components.0.effects.redirect'));
    }

    public function test_the_sign_in_page_asks_for_the_code_of_two_factor_authentication(): void
    {
        $admin = UserModel::factory()->admin()->create(['password' => 'correct horse battery staple']);
        $this->turnOnTwoFactor($admin);
        $snapshot = $this->snapshot('/admin/login', PanelLogin::class);

        $asked = $this->update($snapshot, ['data.email' => $admin->email, 'data.password' => 'correct horse battery staple'], 'authenticate')->assertOk();
        $this->assertGuest();

        // The next step is another request of the same page, still without a session
        $next = $asked->json('components.0.snapshot');
        $this->assertIsString($next);
        $this->update($next, [], 'authenticate')->assertOk();
        $this->assertGuest();
    }

    public function test_an_impersonated_account_without_access_is_told_so_on_the_open_page(): void
    {
        $admin = UserModel::factory()->admin()->create();
        $this->actingAs($admin);
        $snapshot = $this->snapshot('/admin/ayuda', Topbar::class);

        $this->app->make(ImpersonationServiceInterface::class)->start($admin, UserModel::factory()->create(), ImpersonationMode::Simulate);

        $this->update($snapshot, [])->assertForbidden();
    }

    public function test_an_impersonated_account_with_access_works_in_the_panel(): void
    {
        $admin = UserModel::factory()->admin()->create();
        $this->actingAs($admin);
        $snapshot = $this->snapshot('/admin/ayuda', Topbar::class);

        $this->app->make(ImpersonationServiceInterface::class)->start($admin, UserModel::factory()->editor()->create(), ImpersonationMode::Simulate);

        $this->update($snapshot, [])->assertOk();
    }

    public function test_maintenance_changes_nothing(): void
    {
        $admin = UserModel::factory()->admin()->create();
        $this->actingAs($admin);
        $snapshot = $this->snapshot('/admin/ayuda', Topbar::class);
        $this->app->make(SettingsServiceInterface::class)->set('maintenance_enabled', '1');

        $this->update($snapshot, [])->assertOk();
        $this->actingAs(UserModel::factory()->create());
        $this->update($snapshot, [])->assertForbidden();
    }

    /** The session check of the panel, which sends a page to the sign-in form */
    public function test_a_password_changed_elsewhere_is_told_on_the_open_page(): void
    {
        $admin = UserModel::factory()->admin()->create();
        $this->actingAs($admin);
        $snapshot = $this->snapshot('/admin/ayuda', Topbar::class);

        // A session as the browser's, from which the guard reads the account
        $guard = Auth::guard();
        $session = [$guard->getName() => $admin->getAuthIdentifier(), 'password_hash_web' => $guard->hashPasswordForCookie($admin->getAuthPassword())];
        $this->signOut();
        $this->withSession($session);
        $this->update($snapshot, [])->assertOk();

        $admin->forceFill(['password' => 'another password entirely'])->save();
        $this->signOut();
        $this->withSession($session);
        $this->update($snapshot, [])->assertUnauthorized();
        $this->assertGuest();

        // Opening a page still goes to the sign-in form
        $this->signOut();
        $this->withSession($session);
        $this->get('/admin/ayuda')->assertRedirect('/admin/login');
    }

    /** A page keeps its own answers: the sign-in form for a guest, «Seguridad» for a paused role */
    public function test_opening_a_page_answers_as_always(): void
    {
        $this->roleRequiringTwoFactor('tesoreria', ['admin.access']);

        $this->get('/admin/ayuda')->assertRedirect('/admin/login');
        $this->actingAs($this->accountHolding(['tesoreria']))->get('/admin/ayuda')->assertRedirect(route('profile.show', ['tab' => 'seguridad']));
        $this->actingAs(UserModel::factory()->create())->get('/admin/ayuda')->assertForbidden();
    }

    /** Livewire repeats a page's middleware by the exact name of the class: a new one has to be declared persistent */
    public function test_every_check_of_the_panel_also_runs_on_its_livewire_requests(): void
    {
        $name = static fn (string $middleware): string => Str::before($middleware, ':');
        $router = $this->app->make('router');
        $route = $router->getRoutes()->getByName('filament.admin.pages.dashboard');
        $livewire = collect($router->getRoutes()->getRoutes())->first(static fn ($route): bool => '/'.$route->uri() === Livewire::getUpdateUri());
        $this->assertNotNull($route);
        $this->assertNotNull($livewire);

        $missing = array_diff(
            array_map($name, $router->gatherRouteMiddleware($route)),
            array_map($name, $this->app->make(PersistentMiddleware::class)->getPersistentMiddleware()),
            array_map($name, $router->gatherRouteMiddleware($livewire)),
            self::COVERED_OTHERWISE,
        );

        $this->assertContains(AdminPanel::get()->getAuthMiddleware()[0], $this->app->make(PersistentMiddleware::class)->getPersistentMiddleware());
        $this->assertSame([], array_values($missing));
    }

    /**
     * @param  array<string, mixed>  $notice
     */
    private function assertDrawn(string $notices, array $notice): void
    {
        $html = $this->update($notices, [], '__dispatch', ['notificationSent', ['notification' => $notice]])->assertOk()->json('components.0.effects.html');

        $this->assertIsString($html);
        $this->assertStringContainsString('The session has expired', $html);
        $this->assertStringContainsString('What you wrote is still here', $html);
    }
}
