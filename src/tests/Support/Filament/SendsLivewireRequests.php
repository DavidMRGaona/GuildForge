<?php

declare(strict_types=1);

namespace Tests\Support\Filament;

use Illuminate\Testing\TestResponse;
use Livewire\Component;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends a page of the panel the request a browser would, with the page's own snapshot. Livewire::test()
 * does not go through the middleware nor the limits of what a request may carry.
 */
trait SendsLivewireRequests
{
    /**
     * @param  class-string<Component>  $component
     */
    private function snapshot(string $url, string $component): string
    {
        preg_match_all('/wire:snapshot="([^"]+)"/', (string) $this->get($url)->assertOk()->getContent(), $matches);

        foreach ($matches[1] as $encoded) {
            $snapshot = html_entity_decode($encoded, ENT_QUOTES);
            $decoded = json_decode($snapshot, true);

            if (is_array($decoded) && is_array($decoded['memo'] ?? null) && ($decoded['memo']['name'] ?? null) === app('livewire.factory')->resolveComponentName($component)) {
                return $snapshot;
            }
        }

        $this->fail("The page has no {$component} component");
    }

    /** The path the browser gives a value: where it is in the page's data */
    private function pathOf(string $value, string $snapshot): string
    {
        $decoded = json_decode($snapshot, true);
        $path = is_array($decoded) ? $this->search($value, $decoded['data'] ?? null) : null;

        return $path ?? $this->fail("The page's data does not hold {$value}");
    }

    private function search(string $value, mixed $data): ?string
    {
        // Livewire sends an array as [its values, {"s": "arr"}]
        if (is_array($data) && array_is_list($data) && count($data) === 2 && is_array($data[1]) && isset($data[1]['s'])) {
            $data = $data[0];
        }

        if (! is_array($data)) {
            return null;
        }

        foreach ($data as $key => $child) {
            if (is_string($child) && trim($child) === $value) {
                return (string) $key;
            }

            $path = $this->search($value, $child);

            if ($path !== null) {
                return "{$key}.{$path}";
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $updates
     * @param  list<mixed>  $params  what the method called takes
     * @return TestResponse<Response>
     */
    private function update(string $snapshot, array $updates, ?string $method = null, array $params = []): TestResponse
    {
        return $this->sendComponents([[
            'snapshot' => $snapshot,
            'updates' => $updates,
            'calls' => $method === null ? [] : [['path' => '', 'method' => $method, 'params' => $params]],
        ]]);
    }

    /**
     * As Livewire's script sends them: it does not ask for JSON, so an answer that redirects does so here too.
     *
     * @param  list<array<string, mixed>>  $components
     * @return TestResponse<Response>
     */
    private function sendComponents(array $components): TestResponse
    {
        // Livewire remembers the last page whose middleware it ran until the process ends, and a test sends several
        // requests in one
        Livewire::flushState();

        return $this->postJson(Livewire::getUpdateUri(), ['components' => $components], ['X-Livewire' => '1', 'Accept' => '*/*']);
    }

    /** Without the session of whoever opened the page */
    private function signOut(): void
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
    }
}
