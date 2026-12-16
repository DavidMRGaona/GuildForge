<?php

declare(strict_types=1);

namespace App\Application\Analytics\DTOs;

/**
 * A usage event ready to leave (core#943): already checked against the catalogue, flat and short.
 * Carried by the queued job that sends it.
 */
final readonly class UsageEventDTO
{
    /**
     * @param  array<string, string|bool>  $data  declared properties plus `module`, `audience` and `origin`
     */
    public function __construct(
        public string $name,
        public array $data,
        public string $url,
        public ?string $pseudonym,
        public bool $panel,
        /** When it was recorded (Unix seconds): it may leave a little later */
        public int $timestamp,
        /** The person's address, for an event of a web request: only sent so Umami joins their session */
        #[\SensitiveParameter]
        public ?string $ip = null,
        #[\SensitiveParameter]
        public ?string $userAgent = null,
    ) {}

    /**
     * An event queued before the address and User-Agent existed goes without them, as it was made.
     *
     * @param  array<string, mixed>  $data
     */
    public function __unserialize(
        #[\SensitiveParameter]
        array $data,
    ): void {
        $this->name = $data['name'];
        $this->data = $data['data'];
        $this->url = $data['url'];
        $this->pseudonym = $data['pseudonym'];
        $this->panel = $data['panel'];
        $this->timestamp = $data['timestamp'];
        $this->ip = $data['ip'] ?? null;
        $this->userAgent = $data['userAgent'] ?? null;
    }
}
