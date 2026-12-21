<?php

declare(strict_types=1);

namespace App\Application\Payments\DTOs;

use App\Application\Payments\Enums\PaymentReadOutcome;

/**
 * One history page as the core read it (core#1024): its valid payments, the cursor of the next page and
 * what was left out of it. `$rejectedIds` are payments the source holds but that broke the contract: a
 * consumer never takes them for payments that no longer exist. `$rejectedCount` also counts those
 * without a usable id. Not read: everything empty, and a walk stops there.
 */
final readonly class PaymentHistoryResultDTO
{
    /**
     * @param  list<PaymentDTO>  $payments
     * @param  list<string>  $rejectedIds
     */
    private function __construct(
        public PaymentReadOutcome $outcome,
        public array $payments = [],
        public ?string $nextCursor = null,
        public array $rejectedIds = [],
        public int $rejectedCount = 0,
    ) {}

    /**
     * @param  list<PaymentDTO>  $payments
     * @param  list<string>  $rejectedIds
     */
    public static function read(array $payments, ?string $nextCursor, array $rejectedIds = [], int $rejectedCount = 0): self
    {
        return new self(PaymentReadOutcome::Read, $payments, $nextCursor, $rejectedIds, $rejectedCount);
    }

    public static function missing(): self
    {
        return new self(PaymentReadOutcome::Missing);
    }

    public static function failed(): self
    {
        return new self(PaymentReadOutcome::Failed);
    }

    public function isRead(): bool
    {
        return $this->outcome === PaymentReadOutcome::Read;
    }

    /** Whether it was read and no page follows; a page that could not be read is never the last one */
    public function isLast(): bool
    {
        return $this->isRead() && $this->nextCursor === null;
    }
}
