<?php

declare(strict_types=1);

namespace App\Infrastructure\Analytics\Usage;

use App\Application\Analytics\DTOs\AnalyticsInstallationDTO;
use App\Application\Analytics\DTOs\UsageEventDTO;
use App\Application\Analytics\Services\AnalyticsConfigurationInterface;
use App\Application\Analytics\Services\UsageEventSenderInterface;
use App\Domain\Analytics\Enums\AnalyticsAudience;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Sends a batch of usage events to Umami (core#943), once: whatever fails is warned and dropped,
 * never retried and never kept as a failed job. Asks again whether analytics is on before sending:
 * switched off meanwhile, what is left is dropped. Encrypted on the queue, since it carries the
 * day's pseudonyms and, for events of a web request, the person's address and User-Agent (core#993).
 *
 * The panel's events go to the panel's website while the panel is measured; otherwise to the
 * site's, with the audience `staff`.
 */
final class SendUsageEventsJob implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 30;

    /**
     * @param  list<UsageEventDTO>  $events
     */
    public function __construct(
        public readonly array $events,
    ) {}

    public function handle(AnalyticsConfigurationInterface $configuration, UsageEventSenderInterface $sender): void
    {
        $site = $configuration->site();
        if (! $site instanceof AnalyticsInstallationDTO || $this->events === []) {
            return;
        }

        $panelWebsite = $configuration->measuresPanel() ? $site->panelWebsiteId : null;
        $hostname = $this->hostname();

        $items = [];
        foreach ($this->events as $event) {
            $items[] = ['type' => 'event', 'payload' => $this->payload($event, $site, $panelWebsite, $hostname)];
        }

        $sender->send($site->hostUrl, $items);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(UsageEventDTO $event, AnalyticsInstallationDTO $site, ?string $panelWebsite, string $hostname): array
    {
        $data = $event->data;
        $website = $site->websiteId;

        if ($event->panel) {
            if ($panelWebsite !== null) {
                $website = $panelWebsite;
            } else {
                $data['audience'] = AnalyticsAudience::Staff->value;
            }
        }

        $payload = [
            'website' => $website,
            'hostname' => $hostname,
            'url' => $event->url,
            'name' => $event->name,
            'data' => $data,
            'timestamp' => $event->timestamp,
        ];

        if ($event->pseudonym !== null) {
            $payload['id'] = $event->pseudonym;
        }

        // Per item: Umami's batch hands each one to /api/send, which takes them from the payload
        if ($event->ip !== null && $event->userAgent !== null) {
            $payload['ip'] = $event->ip;
            $payload['userAgent'] = $event->userAgent;
        }

        return $payload;
    }

    private function hostname(): string
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        return is_string($host) ? strtolower($host) : 'localhost';
    }
}
