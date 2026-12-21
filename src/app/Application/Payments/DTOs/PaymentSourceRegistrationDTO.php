<?php

declare(strict_types=1);

namespace App\Application\Payments\DTOs;

/**
 * What the registry keeps of a payment source (core#1024): its type, its owner (null for the core) and
 * the class (or container id) to build it from. Never an instance: whoever reads the source builds it
 * in its own request or job.
 */
final readonly class PaymentSourceRegistrationDTO
{
    public function __construct(
        public string $type,
        public ?string $module,
        public string $class,
    ) {}
}
