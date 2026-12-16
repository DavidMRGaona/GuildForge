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
    ) {}
}
