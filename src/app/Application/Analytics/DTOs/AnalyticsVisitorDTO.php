<?php

declare(strict_types=1);

namespace App\Application\Analytics\DTOs;

use App\Domain\Analytics\Enums\AnalyticsAudience;

/**
 * Who a request is for usage analytics (core#942): a daily pseudonym and an audience, never who
 * they are. Plain values, so a job can take the one captured when it was queued.
 */
final readonly class AnalyticsVisitorDTO
{
    public function __construct(
        /** Changes every day and with every session; null without a session */
        public ?string $pseudonym,
        public AnalyticsAudience $audience,
    ) {}
}
