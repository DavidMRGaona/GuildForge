<?php

declare(strict_types=1);

namespace App\Infrastructure\Analytics\Usage;

use App\Application\Analytics\Services\UsageEventSenderInterface;
use Illuminate\Http\Client\Factory as Http;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Posts a batch to Umami's `/api/batch` (core#943): one try with a short wait, a fixed browser
 * User-Agent for the request itself (Umami drops anything its bot check flags, a missing one
 * included). An item of a web request carries the person's address and User-Agent in its payload
 * (core#993), which Umami reads instead of the request's; the system's items carry none. A failure is warned with the number of events and
 * the status alone: never the payload, the address or a pseudonym.
 */
final readonly class UmamiUsageSender implements UsageEventSenderInterface
{
    /** A browser's: Umami records nothing for a User-Agent its bot check flags */
    public const string USER_AGENT = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    private const int TIMEOUT_SECONDS = 5;

    private const int CONNECT_TIMEOUT_SECONDS = 3;

    public function __construct(
        private Http $http,
        private LoggerInterface $logger,
    ) {}

    public function send(string $hostUrl, #[\SensitiveParameter] array $items): bool
    {
        if ($items === []) {
            return true;
        }

        try {
            $response = $this->http
                ->withUserAgent(self::USER_AGENT)
                ->acceptJson()
                ->asJson()
                ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->timeout(self::TIMEOUT_SECONDS)
                ->withoutRedirecting()
                ->post(rtrim($hostUrl, '/').'/api/batch', $items);
        } catch (Throwable $e) {
            $this->logger->warning('Usage events could not reach Umami', [
                'events' => count($items),
                'exception' => $e::class,
            ]);

            return false;
        }

        $errors = $response->successful() ? $response->json('errors') : null;
        if (! $response->successful() || (is_int($errors) && $errors > 0)) {
            $this->logger->warning('Umami refused usage events', [
                'events' => count($items),
                'refused' => is_int($errors) ? $errors : count($items),
                'status' => $response->status(),
            ]);

            return false;
        }

        return true;
    }
}
