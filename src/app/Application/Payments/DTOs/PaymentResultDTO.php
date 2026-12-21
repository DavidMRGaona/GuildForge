<?php

declare(strict_types=1);

namespace App\Application\Payments\DTOs;

use App\Application\Payments\Enums\PaymentReadOutcome;

/**
 * One payment as the core read it (core#1024). Read without a payment means the source does not hold it
 * now, never that it was annulled: only a `withdrawn` notice says that. Not read: it says nothing.
 */
final readonly class PaymentResultDTO
{
    private function __construct(
        public PaymentReadOutcome $outcome,
        public ?PaymentDTO $payment,
    ) {}

    public static function read(?PaymentDTO $payment): self
    {
        return new self(PaymentReadOutcome::Read, $payment);
    }

    public static function missing(): self
    {
        return new self(PaymentReadOutcome::Missing, null);
    }

    public static function failed(): self
    {
        return new self(PaymentReadOutcome::Failed, null);
    }

    public function isRead(): bool
    {
        return $this->outcome === PaymentReadOutcome::Read;
    }
}
