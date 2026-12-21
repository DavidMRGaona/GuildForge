<?php

declare(strict_types=1);

namespace App\Application\Payments\DTOs;

/** A payment source offered now, as a consumer lists it (core#1024); the module is null for the core. */
final readonly class PaymentSourceSummaryDTO
{
    public function __construct(
        public string $type,
        public string $label,
        public ?string $module,
    ) {}
}
