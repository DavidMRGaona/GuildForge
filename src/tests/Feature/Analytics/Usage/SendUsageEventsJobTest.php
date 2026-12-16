<?php

declare(strict_types=1);

namespace Tests\Feature\Analytics\Usage;

use App\Application\Analytics\DTOs\UsageEventDTO;
use App\Infrastructure\Analytics\Usage\SendUsageEventsJob;
use App\Infrastructure\Analytics\Usage\UmamiUsageSender;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Support\Analytics\EnablesAnalytics;
use Tests\TestCase;

/**
 * Sending a batch to Umami (core#943): one request, the server's own User-Agent, never the
 * person's address, and a failure that never throws nor logs what was sent.
 */
final class SendUsageEventsJobTest extends TestCase
{
    use EnablesAnalytics;
    use LazilyRefreshDatabase;

    private const string PSEUDONYM = '0123456789abcdef0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->enableAnalytics();
    }

    public function test_a_batch_is_sent_once_to_umami(): void
    {
        Http::fake(['umami.example.org/*' => Http::response(['size' => 2, 'processed' => 2, 'errors' => 0, 'details' => []])]);

        $this->runJob([$this->event(), $this->event(panel: false, pseudonym: null)]);

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request): bool {
            $items = $request->data();
            $first = $items[0]['payload'] ?? [];
            $second = $items[1]['payload'] ?? [];

            return $request->url() === 'https://umami.example.org/api/batch'
                && $request->method() === 'POST'
                && $request->header('User-Agent') === [UmamiUsageSender::USER_AGENT]
                && count($items) === 2
                && ($items[0]['type'] ?? null) === 'event'
                && $first['website'] === self::ANALYTICS_WEBSITE_ID
                && $first['hostname'] === 'example.test'
                && $first['url'] === '/actividades'
                && $first['name'] === 'example.thing.done'
                && $first['id'] === self::PSEUDONYM
                && $first['timestamp'] === 1_700_000_000
                && $first['data'] === ['kind' => 'quick', 'module' => 'example', 'audience' => 'member', 'origin' => 'person']
                && ! array_key_exists('ip', $first)
                && ! array_key_exists('userAgent', $first)
                && ! array_key_exists('id', $second);
        });
    }

    public function test_an_event_with_a_person_goes_with_their_address_and_user_agent_and_one_without_does_not(): void
    {
        Http::fake(['umami.example.org/*' => Http::response(['errors' => 0])]);

        $this->runJob([
            $this->event(ip: '203.0.113.7', userAgent: 'Agente/1.0'),
            $this->event(ip: '198.51.100.9', userAgent: 'Otro/2.0'),
            $this->event(pseudonym: null),
        ]);

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request): bool {
            $items = $request->data();

            return $items[0]['payload']['ip'] === '203.0.113.7'
                && $items[0]['payload']['userAgent'] === 'Agente/1.0'
                && $items[1]['payload']['ip'] === '198.51.100.9'
                && $items[1]['payload']['userAgent'] === 'Otro/2.0'
                && ! array_key_exists('ip', $items[2]['payload'])
                && ! array_key_exists('userAgent', $items[2]['payload'])
                && $request->header('User-Agent') === [UmamiUsageSender::USER_AGENT];
        });
    }

    public function test_a_failure_never_logs_the_address_or_user_agent(): void
    {
        $log = Log::spy();
        Http::fake(static fn () => throw new ConnectionException('Could not reach 203.0.113.7 as Agente/1.0'));

        $this->runJob([$this->event(ip: '203.0.113.7', userAgent: 'Agente/1.0')]);

        $log->shouldHaveReceived('warning')->withArgs(
            fn (string $message, array $context): bool => ! str_contains(json_encode([$message, $context], JSON_THROW_ON_ERROR), '203.0.113.7')
                && ! str_contains(json_encode([$message, $context], JSON_THROW_ON_ERROR), 'Agente'),
        )->once();
    }

    public function test_panel_events_go_to_the_panels_website_while_it_is_measured(): void
    {
        Http::fake(['umami.example.org/*' => Http::response(['errors' => 0])]);

        $this->runJob([$this->event(panel: true, audience: 'staff', origin: 'staff')]);

        Http::assertSent(fn (Request $request): bool => $request->data()[0]['payload']['website'] === self::ANALYTICS_PANEL_WEBSITE_ID);
    }

    public function test_panel_events_go_to_the_site_as_staff_when_the_panel_is_not_measured(): void
    {
        Http::fake(['umami.example.org/*' => Http::response(['errors' => 0])]);
        $this->enableAnalytics(['analytics.panel_website_id' => null]);

        $this->runJob([$this->event(panel: true, audience: 'member', origin: 'staff')]);

        Http::assertSent(fn (Request $request): bool => $request->data()[0]['payload']['website'] === self::ANALYTICS_WEBSITE_ID
            && $request->data()[0]['payload']['data']['audience'] === 'staff');
    }

    public function test_panel_events_go_to_the_site_when_measuring_the_panel_is_off(): void
    {
        Http::fake(['umami.example.org/*' => Http::response(['errors' => 0])]);
        $this->enableAnalytics(measurePanel: false);

        $this->runJob([$this->event(panel: true, audience: 'staff', origin: 'staff')]);

        Http::assertSent(fn (Request $request): bool => $request->data()[0]['payload']['website'] === self::ANALYTICS_WEBSITE_ID);
    }

    public function test_nothing_is_sent_once_switched_off(): void
    {
        Http::fake();
        $this->switchAnalytics(false);

        $this->runJob([$this->event()]);

        Http::assertNothingSent();
    }

    public function test_a_failing_umami_never_throws_and_never_logs_what_was_sent(): void
    {
        $log = Log::spy();
        Http::fake(['umami.example.org/*' => Http::response('down', 502)]);

        $this->runJob([$this->event()]);

        $log->shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $context === ['events' => 1, 'refused' => 1, 'status' => 502])->once();
    }

    public function test_an_unreachable_umami_never_throws(): void
    {
        $log = Log::spy();
        Http::fake(static fn () => throw new ConnectionException('Could not resolve host umami.example.org for /actividades'));

        $this->runJob([$this->event()]);

        $log->shouldHaveReceived('warning')->withArgs(
            fn (string $message, array $context): bool => $context === ['events' => 1, 'exception' => ConnectionException::class],
        )->once();
    }

    public function test_items_umami_refuses_are_warned_by_count(): void
    {
        $log = Log::spy();
        Http::fake(['umami.example.org/*' => Http::response(['size' => 2, 'processed' => 1, 'errors' => 1, 'details' => [['index' => 1]]])]);

        $this->runJob([$this->event(), $this->event()]);

        $log->shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $context === ['events' => 2, 'refused' => 1, 'status' => 200])->once();
    }

    public function test_it_is_tried_once_and_encrypted_on_the_queue(): void
    {
        $job = new SendUsageEventsJob([$this->event()]);

        $this->assertSame(1, $job->tries);
        $this->assertContains(ShouldBeEncrypted::class, class_implements($job));
    }

    /**
     * @param  list<UsageEventDTO>  $events
     */
    private function runJob(array $events): void
    {
        $this->app->call([new SendUsageEventsJob($events), 'handle']);
    }

    private function event(bool $panel = false, ?string $pseudonym = self::PSEUDONYM, string $audience = 'member', string $origin = 'person', ?string $ip = null, ?string $userAgent = null): UsageEventDTO
    {
        return new UsageEventDTO(
            name: 'example.thing.done',
            data: ['kind' => 'quick', 'module' => 'example', 'audience' => $audience, 'origin' => $origin],
            url: '/actividades',
            pseudonym: $pseudonym,
            panel: $panel,
            timestamp: 1_700_000_000,
            ip: $ip,
            userAgent: $userAgent,
        );
    }
}
