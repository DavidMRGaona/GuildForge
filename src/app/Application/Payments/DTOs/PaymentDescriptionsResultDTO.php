<?php

declare(strict_types=1);

namespace App\Application\Payments\DTOs;

use App\Application\Payments\Enums\PaymentReadOutcome;

/**
 * Payments described for the person viewing, as the core read them (core#1024): only those asked for, in
 * a list (numeric ids would turn into int keys in a map; use find()). Not read: nothing to show.
 */
final readonly class PaymentDescriptionsResultDTO
{
    /**
     * @param  list<PaymentDescriptionDTO>  $descriptions
     */
    private function __construct(
        public PaymentReadOutcome $outcome,
        public array $descriptions,
    ) {}

    /**
     * @param  list<PaymentDescriptionDTO>  $descriptions
     */
    public static function read(array $descriptions): self
    {
        return new self(PaymentReadOutcome::Read, $descriptions);
    }

    public static function missing(): self
    {
        return new self(PaymentReadOutcome::Missing, []);
    }

    public static function failed(): self
    {
        return new self(PaymentReadOutcome::Failed, []);
    }

    public function isRead(): bool
    {
        return $this->outcome === PaymentReadOutcome::Read;
    }

    /** @param  string  $paymentId  as PaymentDTO keeps it (a UUID in lower case) */
    public function find(string $paymentId): ?PaymentDescriptionDTO
    {
        return array_find(
            $this->descriptions,
            static fn (PaymentDescriptionDTO $description): bool => $description->paymentId === $paymentId,
        );
    }
}
