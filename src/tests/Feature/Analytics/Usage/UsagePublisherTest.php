<?php

declare(strict_types=1);

namespace Tests\Feature\Analytics\Usage;

use App\Application\Analytics\DTOs\UsageActorDTO;
use App\Application\Analytics\DTOs\UsageEventDefinitionDTO;
use App\Application\Analytics\DTOs\UsageEventDTO;
use App\Application\Analytics\DTOs\UsagePropertyDTO;
use App\Application\Analytics\Services\AnalyticsVisitorInterface;
use App\Application\Analytics\Services\UsageEventCatalogInterface;
use App\Application\Analytics\Services\UsagePublisherInterface;
use App\Application\Impersonation\Services\ImpersonationServiceInterface;
use App\Domain\Analytics\Enums\UsageEventSource;
use App\Domain\Analytics\Enums\UsageOrigin;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Infrastructure\Analytics\AnalyticsExclusions;
use App\Infrastructure\Analytics\Usage\RequestUsageActor;
use App\Infrastructure\Analytics\Usage\SendUsageEventsJob;
use App\Infrastructure\Analytics\Usage\UsageActorSeal;
use App\Infrastructure\Analytics\Usage\UsageEventBuffer;
use App\Infrastructure\Analytics\Usage\UsagePagePath;
use App\Infrastructure\Impersonation\SafetyNet\ImpersonationSafetyNet;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Tests\Support\Analytics\EnablesAnalytics;
use Tests\TestCase;

/**
 * The server's publisher (core#943): declared events only, after the commit, never while
 * impersonating, asked not to track or switched off.
 */
final class UsagePublisherTest extends TestCase
{
    use EnablesAnalytics;
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->enableAnalytics();
        app(UsageEventCatalogInterface::class)->registerMany([
            new UsageEventDefinitionDTO('example.thing.done', 'Cosa hecha', [
                'kind' => UsagePropertyDTO::choice(['quick', 'slow']),
                'count' => UsagePropertyDTO::bucket(),
            ]),
            new UsageEventDefinitionDTO('example.button.clicked', 'Solo del navegador', [], UsageEventSource::Browser),
        ], 'example');
    }

    public function test_a_declared_event_leaves_from_a_request_with_its_page_and_who(): void
    {
        $this->recordingRoute('/actividades/{thing}', static function (): void {
            app(UsagePublisherInterface::class)->record('example.thing.done', [
                'kind' => 'quick',
                'count' => 3,
                'email' => 'ana@example.org',
            ]);
        });

        $this->get('/actividades/0b8e7c2a-5d4e-4f1a-9c3b-2a1d0e9f8c7b?token=secreto')->assertOk();

        $events = $this->pushedEvents();
        $this->assertCount(1, $events);
        $event = $events[0];
        $this->assertSame('example.thing.done', $event->name);
        $this->assertSame([
            'kind' => 'quick',
            'count' => '2-5',
            'module' => 'example',
            'audience' => 'guest',
            'origin' => 'person',
        ], $event->data);
        $this->assertSame('/actividades/*', $event->url);
        $this->assertIsString($event->pseudonym);
        $this->assertSame(32, strlen($event->pseudonym));
        $this->assertFalse($event->panel);
    }

    public function test_the_events_of_one_request_leave_in_one_batch(): void
    {
        $this->recordingRoute('/actividades', static function (): void {
            $publisher = app(UsagePublisherInterface::class);
            $publisher->record('example.thing.done', ['kind' => 'quick']);
            $publisher->record('example.thing.done', ['kind' => 'slow']);
        });

        $this->get('/actividades')->assertOk();

        Queue::assertPushed(SendUsageEventsJob::class, 1);
        $this->assertCount(2, $this->pushedEvents());
    }

    public function test_an_undeclared_event_never_leaves(): void
    {
        $this->recordingRoute('/actividades', static function (): void {
            $publisher = app(UsagePublisherInterface::class);
            $publisher->record('example.thing.unknown');
            $publisher->record('other.thing.done');
            $publisher->record('example.button.clicked');
            $publisher->record('not a name');
        });

        $this->get('/actividades')->assertOk();

        Queue::assertNothingPushed();
    }

    public function test_nothing_leaves_when_the_browser_asks_not_to_be_tracked(): void
    {
        $this->recordingRoute('/actividades', static function (): void {
            app(UsagePublisherInterface::class)->record('example.thing.done');
        });

        $this->get('/actividades', ['DNT' => '1'])->assertOk();
        $this->get('/actividades', ['Sec-GPC' => '1'])->assertOk();

        Queue::assertNothingPushed();
    }

    public function test_nothing_leaves_while_switched_off_or_not_installed(): void
    {
        $this->recordingRoute('/actividades', static function (): void {
            app(UsagePublisherInterface::class)->record('example.thing.done');
        });

        $this->switchAnalytics(false);
        $this->get('/actividades')->assertOk();

        $this->installAnalytics(['analytics.website_id' => null]);
        $this->switchAnalytics(true);
        $this->get('/actividades')->assertOk();

        Queue::assertNothingPushed();
    }

    public function test_nothing_leaves_while_impersonating(): void
    {
        $admin = UserModel::factory()->admin()->create();
        $member = UserModel::factory()->create();
        // A fresh fake once the accounts exist: each new account queues the search refresh of its public profile
        Queue::fake();
        $this->recordingRoute('/actividades', static function (): void {
            app(UsagePublisherInterface::class)->record('example.thing.done');
        });

        $this->actingAs($admin);
        $this->app->make(ImpersonationServiceInterface::class)->start($admin, $member, ImpersonationMode::Simulate);

        $this->get('/actividades');
        $this->releaseBuffer();

        Queue::assertNothingPushed();
    }

    public function test_nothing_leaves_inside_the_safety_net(): void
    {
        $this->app->make(ImpersonationSafetyNet::class)->engage();

        app(UsagePublisherInterface::class)->record('example.thing.done');
        $this->releaseBuffer();

        Queue::assertNothingPushed();
    }

    public function test_nothing_leaves_when_the_transaction_rolls_back(): void
    {
        $publisher = app(UsagePublisherInterface::class);

        try {
            DB::transaction(static function () use ($publisher): void {
                $publisher->record('example.thing.done', ['kind' => 'quick']);

                throw new RuntimeException('rolled back');
            });
        } catch (RuntimeException) {
            // expected
        }

        DB::transaction(static function () use ($publisher): void {
            $publisher->record('example.thing.done', ['kind' => 'slow']);
        });
        $this->releaseBuffer();

        $events = $this->pushedEvents();
        $this->assertCount(1, $events);
        $this->assertSame('slow', $events[0]->data['kind']);
    }

    public function test_without_a_request_it_is_the_system(): void
    {
        app(UsagePublisherInterface::class)->record('example.thing.done');
        $this->releaseBuffer();

        $event = $this->pushedEvents()[0];
        $this->assertNull($event->pseudonym);
        $this->assertSame('system', $event->data['origin']);
        $this->assertSame('system', $event->data['audience']);
        $this->assertSame('/_server/example', $event->url);
    }

    public function test_a_queued_job_records_with_the_actor_captured_when_queueing(): void
    {
        $captured = null;
        $this->recordingRoute('/actividades', static function () use (&$captured): void {
            $captured = app(UsagePublisherInterface::class)->currentActor();
        });
        $this->actingAs(UserModel::factory()->create())->get('/actividades')->assertOk();

        $this->assertInstanceOf(UsageActorDTO::class, $captured);
        $actor = unserialize(serialize($captured));
        app(UsagePublisherInterface::class)->record('example.thing.done', [], $actor);
        $this->releaseBuffer();

        $event = $this->pushedEvents()[0];
        $this->assertSame($captured->pseudonym, $event->pseudonym);
        $this->assertSame('member', $event->data['audience']);
        $this->assertSame('person', $event->data['origin']);
        $this->assertSame('/actividades', $event->url);
    }

    public function test_an_actor_captured_from_a_request_that_asked_not_to_be_tracked_records_nothing(): void
    {
        $captured = null;
        $this->recordingRoute('/actividades', static function () use (&$captured): void {
            $captured = app(UsagePublisherInterface::class)->currentActor();
        });
        $this->get('/actividades', ['Sec-GPC' => '1'])->assertOk();

        $this->assertInstanceOf(UsageActorDTO::class, $captured);
        $this->assertFalse($captured->measured);
        app(UsagePublisherInterface::class)->record('example.thing.done', [], $captured);
        $this->releaseBuffer();

        Queue::assertNothingPushed();
    }

    public function test_an_excluded_page_records_with_the_modules_fixed_address(): void
    {
        $this->recordingRoute('/mensajes/{conversation}', static function (): void {
            app(UsagePublisherInterface::class)->record('example.thing.done');
        });

        $this->actingAs(UserModel::factory()->create())->get('/mensajes/abc')->assertOk();

        $this->assertSame('/_server/example', $this->pushedEvents()[0]->url);
    }

    public function test_a_grouped_page_records_as_its_group(): void
    {
        $this->recordingRoute('/miembros/{handle}/algo', static function (): void {
            app(UsagePublisherInterface::class)->record('example.thing.done');
        });

        $this->get('/miembros/ana-garcia/algo')->assertOk();

        $this->assertSame('/miembros/*', $this->pushedEvents()[0]->url);
    }

    public function test_a_failing_check_never_reaches_the_caller(): void
    {
        $this->app->instance(UsageEventCatalogInterface::class, new class implements UsageEventCatalogInterface
        {
            public function registerMany(array $definitions, ?string $module = null): void {}

            public function find(string $name): ?UsageEventDefinitionDTO
            {
                throw new RuntimeException('broken');
            }

            public function clean(UsageEventDefinitionDTO $definition, array $properties): array
            {
                return [];
            }

            public function forBrowser(): array
            {
                return [];
            }

            public function all(): array
            {
                return [];
            }
        });

        app(UsagePublisherInterface::class)->record('example.thing.done');
        $this->releaseBuffer();

        Queue::assertNothingPushed();
    }

    public function test_an_actor_the_core_did_not_seal_is_refused(): void
    {
        $publisher = app(UsagePublisherInterface::class);
        $seal = app(UsageActorSeal::class);
        // Well formed, but a module's: 32 hex characters taken from an account would link days
        $publisher->record('example.thing.done', [], UsageActorDTO::measured(substr(sha1('account-1'), 0, 32), 'member', UsageOrigin::Person, false, '/eventos'));
        // The core's, with a field changed on its way
        $sealed = $seal->seal(UsageActorDTO::measured(str_repeat('a', 32), 'member', UsageOrigin::Person, false, '/eventos'));
        $publisher->record('example.thing.done', [], UsageActorDTO::measured(str_repeat('b', 32), 'member', UsageOrigin::Person, false, '/eventos')->withSeal((string) $sealed->seal));
        // The system's own, unsealed
        $publisher->record('example.thing.done', [], UsageActorDTO::system());
        $this->releaseBuffer();

        Queue::assertNothingPushed();

        $publisher->record('example.thing.done', [], $sealed);
        $this->releaseBuffer();

        $this->assertCount(1, $this->pushedEvents());
    }

    public function test_the_systems_actor_never_stands_for_a_web_request(): void
    {
        $systemActor = app(UsagePublisherInterface::class)->currentActor();
        $this->assertSame(UsageOrigin::System, $systemActor->origin);
        $this->recordingRoute('/actividades', static function () use ($systemActor): void {
            app(UsagePublisherInterface::class)->record('example.thing.done', [], $systemActor);
        });

        $this->get('/actividades', ['DNT' => '1'])->assertOk();
        $this->get('/actividades')->assertOk();

        Queue::assertNothingPushed();
    }

    public function test_a_sealed_actor_is_checked_again(): void
    {
        $publisher = app(UsagePublisherInterface::class);
        $seal = app(UsageActorSeal::class);
        $madeUp = [
            UsageActorDTO::measured('ana@example.org', 'member', UsageOrigin::Person, false, '/eventos'),
            UsageActorDTO::measured(str_repeat('a', 32), 'admin', UsageOrigin::Person, false, '/eventos'),
            UsageActorDTO::measured(str_repeat('a', 32), 'member', UsageOrigin::Person, false, '/eventos?email=ana@example.org'),
            UsageActorDTO::measured(str_repeat('a', 32), 'member', UsageOrigin::Person, false, '/perfil'),
            UsageActorDTO::measured(str_repeat('a', 32), 'member', UsageOrigin::Person, false, '/miembros/ana-garcia'),
            UsageActorDTO::measured(str_repeat('a', 32), 'member', UsageOrigin::Person, false, '/eventos/0b8e7c2a-5d4e-4f1a-9c3b-2a1d0e9f8c7b'),
            UsageActorDTO::measured(str_repeat('a', 32), 'member', UsageOrigin::Person, false, 'https://example.org/eventos'),
            // An address of the other kind: the panel's for a site actor, the site's for a panel one
            UsageActorDTO::measured(str_repeat('a', 32), 'staff', UsageOrigin::Staff, true, '/eventos'),
            UsageActorDTO::measured(str_repeat('a', 32), 'member', UsageOrigin::Person, false, '/admin/events/{record}/edit'),
            UsageActorDTO::measured(str_repeat('a', 32), 'staff', UsageOrigin::Staff, true, '/_server/example'),
        ];

        foreach ($madeUp as $actor) {
            $publisher->record('example.thing.done', [], $seal->seal($actor));
        }
        $publisher->record('example.thing.done', [], $seal->seal(UsageActorDTO::measured(str_repeat('a', 32), 'member', UsageOrigin::Person, false, '/eventos/*')));
        $this->releaseBuffer();

        $events = $this->pushedEvents();
        $this->assertCount(1, $events);
        $this->assertSame('/eventos/*', $events[0]->url);
    }

    public function test_nobody_but_the_panel_recorder_publishes_panel_events(): void
    {
        app(UsagePublisherInterface::class)->record('panel.tag.created', ['resource' => 'tag', 'action' => 'create', 'module' => 'forum']);
        $this->releaseBuffer();

        Queue::assertNothingPushed();
    }

    public function test_a_publisher_kept_from_an_earlier_request_writes_to_the_current_one(): void
    {
        $publisher = app(UsagePublisherInterface::class);
        app(UsageEventBuffer::class);
        $this->app->forgetScopedInstances();

        $publisher->record('example.thing.done');
        $this->releaseBuffer();

        $this->assertCount(1, $this->pushedEvents());
    }

    public function test_a_form_sent_elsewhere_counts_on_the_page_it_was_sent_from(): void
    {
        Route::middleware('web')->post('/acciones/{thing}', static function (): string {
            app(UsagePublisherInterface::class)->record('example.thing.done');

            return 'ok';
        })->withoutMiddleware(VerifyCsrfToken::class);

        $this->post('/acciones/0b8e7c2a-5d4e-4f1a-9c3b-2a1d0e9f8c7b', [], ['Referer' => 'https://example.test/eventos/campeonato?token=secreto'])->assertOk();
        $this->post('/acciones/0b8e7c2a-5d4e-4f1a-9c3b-2a1d0e9f8c7b', [], ['Referer' => 'https://example.org/eventos/campeonato'])->assertOk();
        $this->post('/acciones/0b8e7c2a-5d4e-4f1a-9c3b-2a1d0e9f8c7b', [], ['Referer' => 'https://example.test/perfil'])->assertOk();

        // A request that is never measured names no page, not even the one it came from
        Route::middleware('web')->post('/mensajes/{conversation}/responder', static function (): string {
            app(UsagePublisherInterface::class)->record('example.thing.done');

            return 'ok';
        })->withoutMiddleware(VerifyCsrfToken::class);
        Route::middleware('web')->post('/acciones-marcadas', static function (Request $request): string {
            AnalyticsExclusions::exclude($request);
            app(UsagePublisherInterface::class)->record('example.thing.done');

            return 'ok';
        })->withoutMiddleware(VerifyCsrfToken::class);
        $this->actingAs(UserModel::factory()->create());
        $this->post('/mensajes/abc/responder', [], ['Referer' => 'https://example.test/eventos/campeonato'])->assertOk();
        $this->post('/acciones-marcadas', [], ['Referer' => 'https://example.test/eventos/campeonato'])->assertOk();

        $this->assertSame(['/eventos/campeonato', '/_server/example', '/_server/example', '/_server/example', '/_server/example'], array_map(
            static fn (UsageEventDTO $event): string => $event->url,
            $this->pushedEvents(),
        ));
    }

    public function test_a_form_without_a_same_site_referer_never_takes_the_address_of_its_own_request(): void
    {
        Route::middleware('web')->put('/logros/miembros/{handle}', static function (): string {
            app(UsagePublisherInterface::class)->record('example.thing.done');

            return 'ok';
        })->withoutMiddleware(VerifyCsrfToken::class);

        $this->put('/logros/miembros/ana-garcia')->assertOk();
        $this->put('/logros/miembros/ana-garcia', [], ['Referer' => 'https://otro.example/eventos'])->assertOk();

        $this->assertSame(['/_server/example', '/_server/example'], array_map(
            static fn (UsageEventDTO $event): string => $event->url,
            $this->pushedEvents(),
        ));
    }

    public function test_a_panel_form_without_a_same_site_referer_goes_as_the_panel_root(): void
    {
        Route::middleware('web')->post('/admin/acciones/{thing}', static function (): string {
            Filament::setServingStatus(true);
            app(UsagePublisherInterface::class)->record('example.thing.done');

            return 'ok';
        })->withoutMiddleware(VerifyCsrfToken::class);

        $this->post('/admin/acciones/ana-garcia')->assertOk();

        // The panel's root names nobody; the request's own path might
        $this->assertSame(['/admin'], array_map(
            static fn (UsageEventDTO $event): string => $event->url,
            $this->pushedEvents(),
        ));
    }

    public function test_only_a_console_process_without_a_request_is_the_system(): void
    {
        $app = $this->createStub(Application::class);
        $app->method('runningInConsole')->willReturn(false);
        $actor = fn (): RequestUsageActor => new RequestUsageActor(
            $this->app,
            $app,
            app(AnalyticsVisitorInterface::class),
            app(UsagePagePath::class),
            app(UsageActorSeal::class),
            app(LoggerInterface::class),
        );

        // A web answer with no route (a fallback 404, a global middleware) that asks not to be tracked
        $this->app->instance('request', Request::create('/no-existe', 'GET', server: ['HTTP_DNT' => '1']));
        $this->assertFalse($actor()->current()->measured);

        $this->app->instance('request', Request::create('/no-existe'));
        $current = $actor()->current();
        $this->assertTrue($current->measured);
        $this->assertSame(UsageOrigin::Person, $current->origin);
        $this->assertSame('/no-existe', $current->url);
    }

    private function recordingRoute(string $uri, Closure $record): void
    {
        Route::middleware('web')->get($uri, static function () use ($record): string {
            $record();

            return 'ok';
        });
    }

    private function releaseBuffer(): void
    {
        app(UsageEventBuffer::class)->release();
    }

    /**
     * @return list<UsageEventDTO>
     */
    private function pushedEvents(): array
    {
        $events = [];
        foreach (Queue::pushed(SendUsageEventsJob::class) as $job) {
            array_push($events, ...$job->events);
        }

        return $events;
    }
}
