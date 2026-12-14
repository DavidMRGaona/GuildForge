<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Middleware;

use App\Http\Middleware\AllowCameraOnThisPage;
use App\Http\Middleware\PanelPermissionsPolicy;
use App\Infrastructure\Persistence\Eloquent\Models\TagModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Pages\Page;
use Filament\Resources\Resource as FilamentResource;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Filament\AdminPanel;
use Tests\Support\Filament\CameraFixturePage;
use Tests\Support\Filament\CameraFixtureResource;
use Tests\TestCase;

/**
 * The camera opens only on pages that declare it (core#929): `camera=(self)` on their answers,
 * `camera=()` everywhere else; microphone and geolocation never change.
 */
final class AllowCameraOnThisPageTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string CLOSED = 'camera=(), microphone=(), geolocation=(self)';

    private const string OPEN = 'camera=(self), microphone=(), geolocation=(self)';

    protected function setUp(): void
    {
        parent::setUp();

        Route::get('/test-camera-plain', fn () => response('plain'))->middleware('web');
        Route::post('/test-camera-plain', fn () => response('plain'))->middleware('web');
        Route::get('/test-camera-alias', fn () => response('scanner'))->middleware(['web', AllowCameraOnThisPage::ALIAS]);
        Route::get('/test-camera-class', fn () => response('scanner'))->middleware(['web', AllowCameraOnThisPage::class]);
        Route::get('/test-camera-missing', fn () => abort(404))->middleware(['web', AllowCameraOnThisPage::ALIAS]);
    }

    public function test_a_page_that_does_not_declare_it_keeps_the_camera_closed(): void
    {
        $this->get('/test-camera-plain')
            ->assertOk()
            ->assertHeader('Permissions-Policy', self::CLOSED);
    }

    public function test_a_site_route_declaring_it_by_alias_opens_the_camera_to_the_site_only(): void
    {
        $this->get('/test-camera-alias')
            ->assertOk()
            ->assertHeader('Permissions-Policy', self::OPEN);
    }

    public function test_a_site_route_declaring_it_by_class_opens_the_camera_to_the_site_only(): void
    {
        $this->get('/test-camera-class')
            ->assertOk()
            ->assertHeader('Permissions-Policy', self::OPEN);
    }

    public function test_the_alias_is_registered_for_the_middleware(): void
    {
        $this->assertSame(
            AllowCameraOnThisPage::class,
            Route::getMiddleware()[AllowCameraOnThisPage::ALIAS] ?? null,
        );
    }

    public function test_a_forged_header_query_or_input_never_opens_the_camera(): void
    {
        $forged = [AllowCameraOnThisPage::ATTRIBUTE => '1', 'camera' => 'self'];
        $query = http_build_query($forged);

        $this->get('/test-camera-plain?'.$query, [
            AllowCameraOnThisPage::ATTRIBUTE => '1',
            'Permissions-Policy' => self::OPEN,
        ])->assertHeader('Permissions-Policy', self::CLOSED);

        $this->post('/test-camera-plain?'.$query, $forged, [AllowCameraOnThisPage::ATTRIBUTE => '1'])
            ->assertHeader('Permissions-Policy', self::CLOSED);
    }

    public function test_a_page_answered_after_a_declaring_one_keeps_the_camera_closed(): void
    {
        $this->get('/test-camera-alias')->assertHeader('Permissions-Policy', self::OPEN);
        $this->get('/test-camera-missing');

        $this->get('/test-camera-plain')->assertHeader('Permissions-Policy', self::CLOSED);
        $this->assertCameraNotOpen($this->get('/no-such-page-anywhere'));
    }

    public function test_the_panel_login_keeps_the_camera_closed(): void
    {
        // Until core#929 the panel sent no Permissions-Policy at all, so the browser let any page use the camera
        $this->get('/admin/login')
            ->assertOk()
            ->assertHeader('Permissions-Policy', self::CLOSED);
    }

    public function test_a_panel_page_without_the_declaration_keeps_the_camera_closed(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());

        $this->get(AdminPanel::get()->getUrl() ?? '/admin')
            ->assertOk()
            ->assertHeader('Permissions-Policy', self::CLOSED);
    }

    public function test_the_panel_gets_the_permissions_policy_only_not_the_site_content_security_policy(): void
    {
        // The panel's other headers are a matter of their own: this change adds the camera rule alone
        $this->actingAs(UserModel::factory()->admin()->create());

        $response = $this->get(AdminPanel::get()->getUrl() ?? '/admin');

        $response->assertOk();
        $this->assertFalse($response->headers->has('Content-Security-Policy'));
    }

    public function test_the_panel_sends_the_permissions_policy_before_any_other_of_its_middleware(): void
    {
        // First, so every answer of the panel carries it, also those another middleware ends early
        $ownMiddleware = array_values(array_filter(
            AdminPanel::get()->getMiddleware(),
            static fn (string $middleware): bool => ! str_starts_with($middleware, 'panel:'),
        ));

        $this->assertSame(PanelPermissionsPolicy::class, $ownMiddleware[0] ?? null);
    }

    public function test_a_panel_page_declaring_it_in_its_route_middleware_opens_the_camera(): void
    {
        $this->registerPanelPage(CameraFixturePage::class);
        $this->assertTrue(Route::has('filament.admin.pages.camera-fixture'));
        $this->actingAs(UserModel::factory()->admin()->create());

        $this->get('/admin/camera-fixture')
            ->assertOk()
            ->assertHeader('Permissions-Policy', self::OPEN);
    }

    public function test_resource_pages_declaring_it_open_the_camera_and_the_list_keeps_it_closed(): void
    {
        // The real case: a scanner on the create and edit pages of a module's resource
        $this->registerPanelResource(CameraFixtureResource::class);
        $this->assertTrue(Route::has('filament.admin.resources.camera-things.create'));
        $this->actingAs(UserModel::factory()->admin()->create());
        $thing = TagModel::factory()->create();

        $this->get('/admin/camera-things/create')
            ->assertOk()
            ->assertHeader('Permissions-Policy', self::OPEN);
        $this->get("/admin/camera-things/{$thing->getKey()}/edit")
            ->assertOk()
            ->assertHeader('Permissions-Policy', self::OPEN);
        $this->get('/admin/camera-things')
            ->assertOk()
            ->assertHeader('Permissions-Policy', self::CLOSED);
    }

    public function test_a_page_class_that_declares_it_but_is_not_registered_has_no_route(): void
    {
        // What a disabled module declares: its pages never reach the panel, so nothing answers
        $this->actingAs(UserModel::factory()->admin()->create());

        $this->assertFalse(Route::has('filament.admin.pages.camera-fixture'));
        $response = $this->get('/admin/camera-fixture');

        $response->assertNotFound();
        $this->assertCameraNotOpen($response);
    }

    public function test_the_panel_is_not_a_single_page_application(): void
    {
        // In SPA mode the panel loads once and then swaps pages without a new document, so the
        // header of that first load would rule every later page: the camera would stay closed on
        // a page declaring it, or open on every page reached from one. Each panel page must be a
        // full load carrying its own header (core#929).
        $this->assertFalse(AdminPanel::get()->hasSpaMode());
    }

    /**
     * Registers a page the way the panel registers its own, under the panel's middleware and its
     * authentication, for a page class the panel does not list.
     *
     * @param  class-string<Page>  $page
     */
    private function registerPanelPage(string $page): void
    {
        $panel = AdminPanel::get();

        Route::middleware($panel->getMiddleware())
            ->prefix($panel->getPath())
            ->name("filament.{$panel->getId()}.")
            ->group(function () use ($panel, $page): void {
                // The page names its own route `pages.<slug>`
                Route::middleware($panel->getAuthMiddleware())
                    ->group(fn () => $page::registerRoutes($panel));
            });

        Route::getRoutes()->refreshNameLookups();
    }

    /**
     * Registers a resource the way the panel registers its own (its pages through Filament's own
     * page registration), for a resource the panel does not list.
     *
     * @param  class-string<FilamentResource>  $resource
     */
    private function registerPanelResource(string $resource): void
    {
        $panel = AdminPanel::get();

        Route::middleware($panel->getMiddleware())
            ->prefix($panel->getPath())
            ->name("filament.{$panel->getId()}.")
            ->group(function () use ($panel, $resource): void {
                // The resource names its own routes `resources.<slug>.<page>`
                Route::middleware($panel->getAuthMiddleware())
                    ->group(fn () => $resource::registerRoutes($panel));
            });

        Route::getRoutes()->refreshNameLookups();
    }

    /**
     * @param  TestResponse<Response>  $response
     */
    private function assertCameraNotOpen(TestResponse $response): void
    {
        $this->assertStringNotContainsString('camera=(self)', (string) $response->headers->get('Permissions-Policy'));
    }
}
