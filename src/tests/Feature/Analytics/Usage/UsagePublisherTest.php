<?php

declare(strict_types=1);

namespace Tests\Feature\Analytics\Usage;

use App\Application\Analytics\DTOs\UsageActorDTO;
use App\Application\Analytics\DTOs\UsageEventDefinitionDTO;
use App\Application\Analytics\DTOs\UsageEventDTO;
use App\Application\Analytics\DTOs\UsagePropertyDTO;
use App\Application\Analytics\Services\UsageEventCatalogInterface;
use App\Application\Analytics\Services\UsagePublisherInterface;
use App\Application\Impersonation\Services\ImpersonationServiceInterface;
use App\Domain\Analytics\Enums\UsageEventSource;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Infrastructure\Analytics\Usage\SendUsageEventsJob;
use App\Infrastructure\Analytics\Usage\UsageEventBuffer;
use App\Infrastructure\Impersonation\SafetyNet\ImpersonationSafetyNet;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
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
        $this->recordingRoute('/actividades', static function (): void {
            app(UsagePublisherInterface::class)->record('example.thing.done');
        });

        $this->actingAs($admin);
        $this->app->make(ImpersonationServiceInterface::class)->start($admin, $member, ImpersonationMode::Simulate);

        $this->get('/actividades');
        $this->flushBuffer();

        Queue::assertNothingPushed();
    }

    public function test_nothing_leaves_inside_the_safety_net(): void
    {
        $this->app->make(ImpersonationSafetyNet::class)->engage();

        app(UsagePublisherInterface::class)->record('example.thing.done');
        $this->flushBuffer();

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
        $this->flushBuffer();

        $events = $this->pushedEvents();
        $this->assertCount(1, $events);
        $this->assertSame('slow', $events[0]->data['kind']);
    }

    public function test_without_a_request_it_is_the_system(): void
    {
        app(UsagePublisherInterface::class)->record('example.thing.done');
        $this->flushBuffer();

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
        $this->flushBuffer();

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
        $this->flushBuffer();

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
        $this->flushBuffer();

        Queue::assertNothingPushed();
    }

    private function recordingRoute(string $uri, Closure $record): void
    {
        Route::middleware('web')->get($uri, static function () use ($record): string {
            $record();

            return 'ok';
        });
    }

    private function flushBuffer(): void
    {
        app(UsageEventBuffer::class)->flush();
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
