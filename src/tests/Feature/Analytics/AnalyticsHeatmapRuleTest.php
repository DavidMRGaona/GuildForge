<?php

declare(strict_types=1);

namespace Tests\Feature\Analytics;

use App\Application\Analytics\Services\PublicMiddlewareRegistryInterface;
use App\Domain\Analytics\ValueObjects\AnalyticsPathPattern;
use App\Http\Middleware\ThrottleWhereListed;
use App\Infrastructure\Analytics\AnalyticsExclusions;
use App\Infrastructure\Analytics\AnalyticsHeatmapRule;
use App\Infrastructure\Analytics\PublicMiddlewareRegistry;
use App\Infrastructure\Analytics\RouteFilesFingerprint;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Analytics\HandledThing;
use Tests\Support\Analytics\SluggedThing;
use Tests\Support\Analytics\UnbuildableThing;
use Tests\Support\Analytics\UnclassifiedMiddleware;
use Tests\TestCase;

/**
 * Pages that may carry a heatmap (core#942): Umami's recorder keeps whole addresses, so never one
 * that names somebody or something secret.
 */
final class AnalyticsHeatmapRuleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Test classes live outside `Modules\`, which the real registry requires
        $cache = new Repository(new ArrayStore);
        $this->app->instance(PublicMiddlewareRegistryInterface::class, new PublicMiddlewareRegistry(
            new DailyWarnings('test:', static fn () => $cache),
            'Tests\\Support\\',
        ));
    }

    private function refusal(string $path): ?string
    {
        $pattern = AnalyticsPathPattern::tryFrom($path);
        $this->assertNotNull($pattern);

        return app(AnalyticsHeatmapRule::class)->refusal($pattern);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function publicPages(): array
    {
        return [
            'home' => ['/'],
            'events' => ['/eventos'],
            'every event' => ['/eventos/*'],
            'an event by its slug' => ['/eventos/campeonato-de-primavera'],
            'articles' => ['/articulos/*'],
        ];
    }

    #[DataProvider('publicPages')]
    public function test_public_pages_may_carry_one(string $path): void
    {
        $this->assertNull($this->refusal($path));
    }

    public function test_never_a_public_profile(): void
    {
        $this->assertSame(AnalyticsHeatmapRule::GROUPED, $this->refusal('/miembros/*'));
        $this->assertSame(AnalyticsHeatmapRule::GROUPED, $this->refusal('/miembros/ana-garcia'));
    }

    public function test_never_a_page_that_is_never_measured(): void
    {
        $this->assertSame(AnalyticsHeatmapRule::EXCLUDED, $this->refusal('/perfil'));
        $this->assertSame(AnalyticsHeatmapRule::EXCLUDED, $this->refusal('/mensajes/*'));
        // The mail links name the account
        $this->assertSame(AnalyticsHeatmapRule::EXCLUDED, $this->refusal('/correos/*'));
        // Everything covers everything
        $this->assertNotNull($this->refusal('/*'));
    }

    public function test_never_a_segment_that_looks_like_an_id_or_a_token(): void
    {
        $this->assertSame(AnalyticsHeatmapRule::IDENTIFIER, $this->refusal('/eventos/0190a8d2-7c1e-7cc4-9f3e-0123456789ab'));
        $this->assertSame(AnalyticsHeatmapRule::IDENTIFIER, $this->refusal('/descargas/'.str_repeat('a1', 16)));
        $this->assertSame(AnalyticsHeatmapRule::IDENTIFIER, $this->refusal('/partidas/123'));
    }

    public function test_a_parameter_counts_as_an_id_unless_something_says_it_holds_words(): void
    {
        Route::get('/fichas-libres/{reference}', static fn (string $reference): string => $reference);
        Route::get('/fichas-cerradas/{reference}', static fn (string $reference): string => $reference)->where('reference', '[a-z-]+');
        Route::get('/fichas-abiertas/{reference}', static fn (string $reference): string => $reference)->where('reference', '[a-z0-9-]+');
        Route::get('/fichas-por-slug/{thing}', static fn (SluggedThing $thing): string => 'x');
        Route::get('/fichas-rotas/{thing}', static fn (UnbuildableThing $thing): string => 'x');
        Route::get('/fichas-por-categoria/{category}', static fn (string $category): string => $category);

        $this->assertSame(AnalyticsHeatmapRule::IDENTIFIER, $this->refusal('/fichas-libres/*'));
        $this->assertNull($this->refusal('/fichas-cerradas/*'));
        // A constraint an id fits is no help
        $this->assertSame(AnalyticsHeatmapRule::IDENTIFIER, $this->refusal('/fichas-abiertas/*'));
        $this->assertNull($this->refusal('/fichas-por-slug/*'));
        // How the model is found cannot be read: it may be an id
        $this->assertSame(AnalyticsHeatmapRule::IDENTIFIER, $this->refusal('/fichas-rotas/*'));
        $this->assertNull($this->refusal('/fichas-por-categoria/*'));
    }

    public function test_a_key_other_than_the_primary_one_holds_words_only_when_named_like_words(): void
    {
        Route::get('/por-email/{user:email}', static fn (): string => 'x');
        Route::get('/por-nombre/{thing}', static fn (HandledThing $thing): string => 'x');

        $this->assertSame(AnalyticsHeatmapRule::IDENTIFIER, $this->refusal('/por-email/*'));
        $this->assertSame(AnalyticsHeatmapRule::IDENTIFIER, $this->refusal('/por-nombre/*'));
    }

    public function test_how_a_parameter_is_bound_decides_before_its_name(): void
    {
        Route::get('/categorias/{category:id}', static fn (): string => 'x');
        Route::get('/etiquetas/{tag}', static fn (UserModel $tag): string => $tag->id);
        Route::get('/temas/{tag:slug}', static fn (): string => 'x');

        $this->assertSame(AnalyticsHeatmapRule::IDENTIFIER, $this->refusal('/categorias/*'));
        $this->assertSame(AnalyticsHeatmapRule::IDENTIFIER, $this->refusal('/etiquetas/*'));
        $this->assertNull($this->refusal('/temas/*'));
    }

    public function test_auth_inside_a_middleware_group_of_its_own_counts_too(): void
    {
        Route::middlewareGroup('zona-socios', ['web', 'auth']);
        Route::get('/zona', static fn (): string => 'x')->middleware('zona-socios');

        $this->assertSame(AnalyticsHeatmapRule::PRIVATE, $this->refusal('/zona'));
    }

    public function test_a_new_deploy_never_reads_a_decision_of_the_previous_one(): void
    {
        $pattern = AnalyticsPathPattern::tryFrom('/eventos');
        $this->assertNotNull($pattern);
        $rule = app(AnalyticsHeatmapRule::class);
        config(['updates.core.commit' => 'aaaaaaa']);
        $before = $rule->cacheKey($pattern);

        config(['updates.core.commit' => 'bbbbbbb']);

        $this->assertNotSame($before, $rule->cacheKey($pattern));
        $this->assertStringContainsString('rules:'.AnalyticsExclusions::RULES_VERSION, app(AnalyticsExclusions::class)->routesFingerprint());
    }

    public function test_a_middleware_a_module_adds_to_the_web_group_makes_pages_private_unless_declared(): void
    {
        Route::pushMiddlewareToGroup('web', UnclassifiedMiddleware::class);
        Route::middleware('web')->get('/inicio-del-modulo', static fn (): string => 'x');

        $this->assertSame(AnalyticsHeatmapRule::PRIVATE, $this->refusal('/inicio-del-modulo'));
    }

    public function test_a_declared_middleware_of_a_module_keeps_pages_public(): void
    {
        Route::pushMiddlewareToGroup('web', UnclassifiedMiddleware::class);
        Route::middleware('web')->get('/inicio-del-modulo', static fn (): string => 'x');
        app(PublicMiddlewareRegistryInterface::class)->registerMany([UnclassifiedMiddleware::class], 'example-module', 'Tests\\Support\\Analytics');

        $this->assertNull($this->refusal('/inicio-del-modulo'));
    }

    public function test_a_declaration_does_not_make_public_a_page_behind_something_else(): void
    {
        Route::pushMiddlewareToGroup('web', UnclassifiedMiddleware::class);
        Route::middleware(['web', 'auth'])->get('/reservado-del-modulo', static fn (): string => 'x');
        app(PublicMiddlewareRegistryInterface::class)->registerMany([UnclassifiedMiddleware::class], 'example-module', 'Tests\\Support\\Analytics');

        $this->assertSame(AnalyticsHeatmapRule::PRIVATE, $this->refusal('/reservado-del-modulo'));
    }

    public function test_a_foreign_or_unknown_declaration_is_ignored(): void
    {
        Route::pushMiddlewareToGroup('web', UnclassifiedMiddleware::class);
        Route::middleware('web')->get('/inicio-del-modulo', static fn (): string => 'x');
        Log::shouldReceive('warning')->twice();
        $registry = app(PublicMiddlewareRegistryInterface::class);
        // Not in the module's namespace, and a class that does not exist
        $registry->registerMany([UnclassifiedMiddleware::class], 'other-module', 'Modules\\Other');
        $registry->registerMany(['Tests\\Support\\Analytics\\Missing'], 'example-module', 'Tests\\Support\\Analytics');

        $this->assertSame(AnalyticsHeatmapRule::PRIVATE, $this->refusal('/inicio-del-modulo'));
    }

    public function test_the_declarations_are_part_of_the_fingerprint(): void
    {
        $exclusions = app(AnalyticsExclusions::class);
        $before = $exclusions->routesFingerprint();

        app(PublicMiddlewareRegistryInterface::class)->registerMany([UnclassifiedMiddleware::class], 'example-module', 'Tests\\Support\\Analytics');

        $this->assertNotSame($before, $exclusions->routesFingerprint());
    }

    public function test_never_a_page_only_signed_in_people_see(): void
    {
        Route::get('/foro', static fn (): string => 'x');
        Route::get('/foro/conversaciones', static fn (): string => 'x')->middleware('auth');

        $this->assertSame(AnalyticsHeatmapRule::PRIVATE, $this->refusal('/foro/conversaciones'));
        $this->assertSame(AnalyticsHeatmapRule::PRIVATE, $this->refusal('/foro/*'));
        $this->assertNull($this->refusal('/foro'));
    }

    public function test_decisions_are_kept_in_the_cache_and_not_worked_out_on_every_page(): void
    {
        $pattern = AnalyticsPathPattern::tryFrom('/eventos');
        $this->assertNotNull($pattern);
        $rule = app(AnalyticsHeatmapRule::class);
        Cache::put($rule->cacheKey($pattern), AnalyticsHeatmapRule::PRIVATE);

        $this->assertSame(AnalyticsHeatmapRule::PRIVATE, $rule->refusal($pattern));
    }

    public function test_never_a_prefix_over_pages_addressed_by_an_id(): void
    {
        Route::get('/fichas/{token}', static fn (): string => 'x');
        Route::get('/socios/{member}', static fn (UserModel $member): string => $member->id);
        Route::get('/codigos/{reference}', static fn (): string => 'x')->where('reference', '[0-9]+');
        Route::get('/mesas/{table:slug}', static fn (): string => 'x');

        $this->assertSame(AnalyticsHeatmapRule::IDENTIFIER, $this->refusal('/fichas/*'));
        $this->assertSame(AnalyticsHeatmapRule::IDENTIFIER, $this->refusal('/socios/*'));
        $this->assertSame(AnalyticsHeatmapRule::IDENTIFIER, $this->refusal('/codigos/*'));
        // Bound by a slug: words, not an id
        $this->assertNull($this->refusal('/mesas/*'));
        // Only the page itself, never what hangs from it
        $this->assertNull($this->refusal('/socios'));
    }

    /**
     * @return array<string, array{list<string>}>
     */
    public static function guestRefusingMiddleware(): array
    {
        return [
            'a gate' => [['can:ver-informes']],
            'a guard' => [['auth:sanctum']],
            'an authentication variant' => [['auth.session']],
            'verified' => [['verified']],
            'the verification the site asks for' => [['email.verified-if-required']],
            'a signed link' => [['signed']],
            'an alias nobody knows' => [['alias-desconocido']],
            'a middleware class the rule does not know' => [[UnclassifiedMiddleware::class]],
        ];
    }

    /**
     * @param  list<string>  $middleware
     */
    #[DataProvider('guestRefusingMiddleware')]
    public function test_never_a_page_behind_a_middleware_that_may_refuse_guests(array $middleware): void
    {
        Route::middleware($middleware)->get('/reservado', static fn (): string => 'x');

        $this->assertSame(AnalyticsHeatmapRule::PRIVATE, $this->refusal('/reservado'));
        $this->assertSame(AnalyticsHeatmapRule::PRIVATE, $this->refusal('/reservado'));
    }

    public function test_known_middleware_that_never_refuses_guests_keep_a_page_public(): void
    {
        Route::middleware(['web', 'throttle:60,1'])->get('/abierta', static fn (): string => 'x');

        $this->assertNull($this->refusal('/abierta'));
    }

    public function test_a_new_deploy_without_a_commit_or_cached_routes_never_reads_an_old_decision(): void
    {
        config(['updates.core.commit' => '']);
        $dir = $this->routesFolder('<?php // one');
        $this->app->instance(RouteFilesFingerprint::class, new RouteFilesFingerprint([$dir]));
        $before = app(AnalyticsExclusions::class)->routesFingerprint();

        // The same size and, for the file system, nothing else that tells it apart
        file_put_contents($dir.'/web.php', '<?php // two');
        $this->app->instance(RouteFilesFingerprint::class, new RouteFilesFingerprint([$dir]));
        $after = app(AnalyticsExclusions::class)->routesFingerprint();
        $this->removeFolder($dir);

        $this->assertNotSame($before, $after);
    }

    public function test_the_route_files_fingerprint_follows_the_contents_and_the_extra_files(): void
    {
        $dir = $this->routesFolder('a');
        $extra = $dir.'/app-bootstrap.txt';
        file_put_contents($extra, 'one');
        $value = (new RouteFilesFingerprint([$dir], [$extra]))->value();

        $this->assertSame($value, (new RouteFilesFingerprint([$dir], [$extra]))->value());
        $this->assertNotSame($value, (new RouteFilesFingerprint([$dir]))->value());

        file_put_contents($extra, 'two');
        $this->assertNotSame($value, (new RouteFilesFingerprint([$dir], [$extra]))->value());
        $this->removeFolder($dir);
    }

    public function test_the_application_fingerprint_covers_bootstrap_and_the_routes_folder(): void
    {
        $this->assertNotSame(RouteFilesFingerprint::UNREADABLE, RouteFilesFingerprint::forApplication()->value());
    }

    public function test_something_unreadable_gives_a_constant_mark_and_nothing_is_cached(): void
    {
        $this->app->instance(RouteFilesFingerprint::class, new RouteFilesFingerprint(['/no/existe']));
        $exclusions = app(AnalyticsExclusions::class);
        $pattern = AnalyticsPathPattern::tryFrom('/eventos');
        $this->assertNotNull($pattern);
        $rule = app(AnalyticsHeatmapRule::class);

        $this->assertSame(RouteFilesFingerprint::UNREADABLE, (new RouteFilesFingerprint(['/no/existe']))->value());
        $this->assertSame($rule->cacheKey($pattern), $rule->cacheKey($pattern));
        $this->assertStringContainsString(RouteFilesFingerprint::UNREADABLE, $rule->cacheKey($pattern));

        $this->assertNull($rule->refusal($pattern));
        $exclusions->browserPatterns();
        $this->assertFalse(Cache::has($rule->cacheKey($pattern)));
        $this->assertFalse(Cache::has($exclusions->cacheKey('analytics:excluded:')));
        // A decision made from something unreadable is never read back either
        Cache::put($rule->cacheKey($pattern), AnalyticsHeatmapRule::PRIVATE);
        $worked = 0;
        $exclusions->remembered($rule->cacheKey($pattern), static function () use (&$worked): ?string {
            $worked++;

            return null;
        });
        $this->assertSame(1, $worked);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function corePublicPages(): array
    {
        return [
            'home' => ['/'],
            'about' => ['/nosotros'],
            'gallery' => ['/galeria'],
            'search' => ['/buscar'],
            'an event' => ['/eventos/*'],
            'an article' => ['/articulos/*'],
            'a gallery' => ['/galeria/*'],
            'a legal page' => ['/aviso-legal'],
        ];
    }

    #[DataProvider('corePublicPages')]
    public function test_the_core_public_pages_are_never_private(string $path): void
    {
        $this->assertNotSame(AnalyticsHeatmapRule::PRIVATE, $this->refusal($path));
    }

    public function test_guest_and_parameterised_middleware_keep_a_page_public(): void
    {
        Route::middleware(['web', 'guest', ThrottleWhereListed::class.':messages-people'])->get('/entrada', static fn (): string => 'x');

        $this->assertNull($this->refusal('/entrada'));
    }

    public function test_a_middleware_taken_off_a_route_no_longer_makes_it_private(): void
    {
        Route::middleware('auth')->group(static function (): void {
            Route::get('/zona-a', static fn (): string => 'x');
            Route::get('/zona-b', static fn (): string => 'x')->withoutMiddleware('auth');
        });

        $this->assertSame(AnalyticsHeatmapRule::PRIVATE, $this->refusal('/zona-a'));
        $this->assertNull($this->refusal('/zona-b'));
    }

    private function routesFolder(string $contents): string
    {
        $dir = sys_get_temp_dir().'/routes-'.bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir.'/web.php', $contents);

        return $dir;
    }

    private function removeFolder(string $dir): void
    {
        array_map(unlink(...), glob($dir.'/*') ?: []);
        rmdir($dir);
    }
}
