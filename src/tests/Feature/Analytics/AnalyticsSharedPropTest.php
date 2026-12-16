<?php

declare(strict_types=1);

namespace Tests\Feature\Analytics;

use App\Application\Analytics\DTOs\AnalyticsSettingsDTO;
use App\Application\Analytics\DTOs\UsageEventDefinitionDTO;
use App\Application\Analytics\DTOs\UsagePropertyDTO;
use App\Application\Analytics\Services\AnalyticsSettingsServiceInterface;
use App\Application\Analytics\Services\UsageEventCatalogInterface;
use App\Application\Authorization\Services\AssociationMembershipServiceInterface;
use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\Impersonation\Services\ImpersonationServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Analytics\Enums\UsageEventSource;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Http\Middleware\HandleInertiaRequests;
use App\Infrastructure\Analytics\AnalyticsBrowserConfig;
use App\Infrastructure\Analytics\AnalyticsExclusions;
use App\Infrastructure\Analytics\SessionAnalyticsVisitor;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Analytics\EnablesAnalytics;
use Tests\Support\Analytics\UnreadableInertiaResponse;
use Tests\TestCase;

/**
 * The shared prop `analytics` (core#942): what the browser's tracker gets, and when it gets nothing.
 */
final class AnalyticsSharedPropTest extends TestCase
{
    use EnablesAnalytics;
    use LazilyRefreshDatabase;

    private const string PASSWORD = 'correct horse battery staple';

    public function test_a_guest_gets_the_tracker_settings_with_a_pseudonym(): void
    {
        $this->enableAnalytics();

        $analytics = $this->analytics($this->get('/'));

        $this->assertIsArray($analytics);
        $this->assertSame(self::ANALYTICS_SCRIPT_URL, $analytics['scriptUrl']);
        $this->assertSame('https://umami.example.org', $analytics['hostUrl']);
        $this->assertSame(self::ANALYTICS_WEBSITE_ID, $analytics['websiteId']);
        $this->assertSame('example.test', $analytics['domain']);
        $this->assertSame('guest', $analytics['audience']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', (string) $analytics['pseudonym']);
        $this->assertNull($analytics['recorderUrl']);
        $this->assertSame(['/miembros/*'], $analytics['groupedPaths']);
        $this->assertContains('/perfil', $analytics['excludedPaths']);
        $this->assertContains('/mensajes/*', $analytics['excludedPaths']);
        $this->assertContains('/restablecer-contrasena/*', $analytics['excludedPaths']);
        $this->assertContains('/correos/baja/*', $analytics['excludedPaths']);
        $this->assertContains('/verificar-email/*', $analytics['excludedPaths']);
        $this->assertNotContains('/*', $analytics['excludedPaths']);
        // Never the panel's website
        $this->assertStringNotContainsString(self::ANALYTICS_PANEL_WEBSITE_ID, (string) json_encode($analytics));
    }

    public function test_browser_errors_follow_their_own_setting(): void
    {
        $this->enableAnalytics();
        $this->assertTrue($this->captureErrors());

        app(AnalyticsSettingsServiceInterface::class)->save(new AnalyticsSettingsDTO(enabled: true, captureErrors: false));
        $this->app->forgetScopedInstances();
        $this->assertFalse($this->captureErrors());
    }

    public function test_the_browser_gets_the_events_it_may_send(): void
    {
        $this->enableAnalytics();
        app(UsageEventCatalogInterface::class)->registerMany([
            new UsageEventDefinitionDTO('example.reply.clicked', 'Navegador', ['where' => UsagePropertyDTO::choice(['top'])], UsageEventSource::Browser),
            new UsageEventDefinitionDTO('example.thread.created', 'Servidor'),
        ], 'example');

        $response = $this->get('/');
        $response->assertOk();
        $json = (string) json_encode($response->viewData('page')['props']['analytics'] ?? null);
        $analytics = json_decode($json, true);

        $this->assertIsArray($analytics);
        $this->assertSame([], $analytics['events']['core.page.viewed']);
        $this->assertSame(['where' => ['type' => 'choice', 'choices' => ['top']]], $analytics['events']['example.reply.clicked']);
        $this->assertArrayNotHasKey('example.thread.created', $analytics['events']);
        // Objects for the browser, even when empty
        $this->assertStringContainsString('"core.page.viewed":{}', $json);
    }

    public function test_nothing_without_the_installation(): void
    {
        $this->switchAnalytics(true);

        $this->get('/')->assertInertia(fn (Assert $page) => $page->where('analytics', null));
    }

    public function test_nothing_while_the_panel_switch_is_off(): void
    {
        $this->installAnalytics();
        $this->switchAnalytics(false);

        $this->get('/')->assertInertia(fn (Assert $page) => $page->where('analytics', null));
    }

    public function test_nothing_when_the_browser_asks_not_to_be_tracked(): void
    {
        $this->enableAnalytics();

        $this->get('/', ['DNT' => '1'])->assertInertia(fn (Assert $page) => $page->where('analytics', null));
        $this->get('/', ['Sec-GPC' => '1'])->assertInertia(fn (Assert $page) => $page->where('analytics', null));
    }

    public function test_asking_not_to_be_tracked_leaves_no_seed_in_the_session(): void
    {
        $this->enableAnalytics();

        $this->get('/', ['DNT' => '1'])->assertSessionMissing(SessionAnalyticsVisitor::SEED_KEY);
    }

    public function test_nothing_on_an_excluded_page(): void
    {
        $this->enableAnalytics();
        $user = UserModel::factory()->create();

        $this->actingAs($user)->get('/perfil')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('analytics', null));
        $this->actingAs($user)->get('/avisos')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('analytics', null));
    }

    public function test_nothing_while_impersonating(): void
    {
        $this->enableAnalytics();
        $admin = UserModel::factory()->admin()->create();
        $target = UserModel::factory()->create();
        $this->actingAs($admin);
        $this->app->make(ImpersonationServiceInterface::class)->start($admin, $target, ImpersonationMode::Simulate);

        $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page->where('analytics', null));
    }

    public function test_nothing_while_impersonating_only_to_look(): void
    {
        $this->enableAnalytics();
        $admin = UserModel::factory()->admin()->create();
        $target = UserModel::factory()->create();
        $this->actingAs($admin);
        $this->app->make(ImpersonationServiceInterface::class)->start($admin, $target, ImpersonationMode::ReadOnly);

        $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page->where('analytics', null));
    }

    public function test_nothing_on_a_page_answered_with_an_error_status(): void
    {
        $this->enableAnalytics();
        Route::get('/pagina-con-error', static fn (Request $request) => Inertia::render('Home')->toResponse($request)->setStatusCode(404))
            ->middleware('web');

        $html = $this->get('/pagina-con-error');
        $html->assertNotFound();
        $html->assertInertia(fn (Assert $page) => $page->component('Home')->where('analytics', null));
        $this->assertStringNotContainsString(self::ANALYTICS_WEBSITE_ID, (string) $html->getContent());

        $json = $this->get('/pagina-con-error', ['X-Inertia' => 'true', 'X-Inertia-Version' => $this->inertiaVersion()]);
        $json->assertNotFound();
        $this->assertArrayHasKey('analytics', $json->json('props'));
        $this->assertNull($json->json('props.analytics'));
        $this->assertStringNotContainsString(self::ANALYTICS_WEBSITE_ID, (string) $json->getContent());
    }

    public function test_an_error_page_whose_prop_cannot_be_emptied_goes_out_without_it(): void
    {
        $this->enableAnalytics();
        Route::get('/pagina-ilegible', fn () => new UnreadableInertiaResponse(
            ['component' => 'Home', 'props' => ['analytics' => ['websiteId' => self::ANALYTICS_WEBSITE_ID]]],
            404,
            ['X-Inertia' => 'true'],
        ))->middleware('web');

        $response = $this->get('/pagina-ilegible', ['X-Inertia' => 'true', 'X-Inertia-Version' => $this->inertiaVersion()]);

        $response->assertNotFound();
        $this->assertStringNotContainsString(self::ANALYTICS_WEBSITE_ID, (string) $response->getContent());
    }

    public function test_a_page_marked_by_a_module_is_not_measured(): void
    {
        $this->enableAnalytics();
        Route::get('/pagina-apartada', static function (Request $request) {
            AnalyticsExclusions::exclude($request);

            return Inertia::render('Home');
        })->middleware('web');

        $this->get('/pagina-apartada')->assertOk()->assertInertia(fn (Assert $page) => $page->where('analytics', null));
    }

    public function test_a_failing_tracker_configuration_leaves_the_prop_empty_and_the_page_working(): void
    {
        $this->enableAnalytics();
        $this->app->bind(AnalyticsBrowserConfig::class, static fn () => throw new \RuntimeException('unavailable'));

        $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page->where('analytics', null));
    }

    public function test_nothing_on_the_maintenance_page(): void
    {
        $this->enableAnalytics();
        app(SettingsServiceInterface::class)->set('maintenance_enabled', '1');

        $response = $this->get('/');

        $response->assertStatus(503);
        $response->assertInertia(fn (Assert $page) => $page->component('Maintenance')->where('analytics', null));
    }

    public function test_the_audience_says_who_is_looking_never_who_they_are(): void
    {
        $this->enableAnalytics();
        $member = UserModel::factory()->create();
        $socio = UserModel::factory()->create();
        app(AuthorizationServiceInterface::class)->assignRole($socio, AssociationMembershipServiceInterface::DEFAULT_ROLE);
        $staff = UserModel::factory()->editor()->create();

        $this->assertSame('member', $this->analytics($this->actingAs($member)->get('/'))['audience'] ?? null);
        $this->assertSame('socio', $this->analytics($this->actingAs($socio)->get('/'))['audience'] ?? null);
        $this->assertSame('staff', $this->analytics($this->actingAs($staff)->get('/'))['audience'] ?? null);

        $json = (string) json_encode($this->analytics($this->actingAs($member)->get('/')));
        $this->assertStringNotContainsString($member->id, $json);
        $this->assertStringNotContainsString($member->email, $json);
    }

    public function test_a_failing_audience_check_counts_as_member(): void
    {
        $this->enableAnalytics();
        $this->app->instance(AssociationMembershipServiceInterface::class, new class implements AssociationMembershipServiceInterface
        {
            public function roleName(): ?string
            {
                return null;
            }

            public function isAssociationMember(object $user): bool
            {
                throw new \RuntimeException('membership unreadable');
            }
        });

        $analytics = $this->analytics($this->actingAs(UserModel::factory()->create())->get('/'));

        $this->assertSame('member', $analytics['audience'] ?? null);
    }

    public function test_the_pseudonym_stays_all_day_and_changes_the_next_one(): void
    {
        $this->enableAnalytics();
        $this->travelTo(now()->setTime(10, 0));

        $morning = $this->analytics($this->get('/'))['pseudonym'] ?? null;
        $this->travelTo(now()->setTime(11, 0));
        $later = $this->analytics($this->get('/'))['pseudonym'] ?? null;
        $this->travelTo(now()->addDay());
        $tomorrow = $this->analytics($this->get('/'))['pseudonym'] ?? null;

        $this->assertNotNull($morning);
        $this->assertSame($morning, $later);
        $this->assertNotSame($morning, $tomorrow);
    }

    public function test_the_pseudonym_survives_signing_in_and_goes_with_signing_out(): void
    {
        $this->enableAnalytics();
        $user = UserModel::factory()->create(['password' => self::PASSWORD]);

        $guest = $this->analytics($this->get('/'))['pseudonym'] ?? null;
        $this->post('/iniciar-sesion', ['email' => $user->email, 'password' => self::PASSWORD])->assertRedirect();
        $this->assertAuthenticatedAs($user);
        $signedIn = $this->analytics($this->get('/'))['pseudonym'] ?? null;

        $this->post(route('logout'));
        $this->assertGuest();
        $afterwards = $this->analytics($this->get('/'))['pseudonym'] ?? null;

        $this->assertNotNull($guest);
        $this->assertSame($guest, $signedIn);
        $this->assertNotSame($guest, $afterwards);
    }

    public function test_two_sessions_never_share_a_pseudonym(): void
    {
        $this->enableAnalytics();

        $first = $this->analytics($this->get('/'))['pseudonym'] ?? null;
        $this->flushSession();
        $second = $this->analytics($this->get('/'))['pseudonym'] ?? null;

        $this->assertNotSame($first, $second);
    }

    public function test_a_heatmap_page_gets_the_recorder(): void
    {
        $this->enableAnalytics(['analytics.heatmap_paths' => '/']);

        $this->assertSame('https://umami.example.org/recorder.js', $this->analytics($this->get('/'))['recorderUrl'] ?? null);
    }

    private function inertiaVersion(): string
    {
        return (string) app(HandleInertiaRequests::class)->version(request());
    }

    private function captureErrors(): mixed
    {
        return $this->analytics($this->get('/'))['captureErrors'] ?? null;
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return array<string, mixed>|null
     */
    private function analytics(TestResponse $response): ?array
    {
        $response->assertOk();
        /** @var array{props: array<string, mixed>} $page */
        $page = $response->viewData('page');
        $analytics = $page['props']['analytics'] ?? null;

        return is_array($analytics) ? $analytics : null;
    }
}
