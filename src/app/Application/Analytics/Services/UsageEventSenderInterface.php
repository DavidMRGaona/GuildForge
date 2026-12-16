<?php

declare(strict_types=1);

namespace App\Application\Analytics\Services;

/**
 * Hands usage events to Umami (core#943), from a queued job only: never within a request.
 */
interface UsageEventSenderInterface
{
    /**
     * Sends one batch, once, with a short wait. Never throws.
     *
     * @param  string  $hostUrl  base of Umami's API
     * @param  list<array{type: string, payload: array<string, mixed>}>  $items  shaped like `/api/send`'s body
     * @return bool whether Umami took every item
     */
    public function send(string $hostUrl, #[\SensitiveParameter] array $items): bool;
}
