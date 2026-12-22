<?php

declare(strict_types=1);

namespace App\Domain\Privacy\ValueObjects;

use App\Domain\Privacy\Enums\RetentionPeriodKey;

/**
 * What a site chose for one retention period: its amount (in the period's unit) and whether it is
 * on. A period switched off keeps its amount, so switching it back on starts from it.
 */
final readonly class RetentionSetting
{
    public function __construct(
        public int $amount,
        public bool $enabled,
    ) {}

    public static function defaultFor(RetentionPeriodKey $key): self
    {
        return new self($key->defaultAmount(), true);
    }

    /**
     * The period in force, or null while it is switched off.
     */
    public function period(RetentionPeriodKey $key): ?RetentionPeriod
    {
        return $this->enabled ? new RetentionPeriod($this->amount, $key->unit()) : null;
    }

    /**
     * The amount in force, or null while it is switched off: what the change history compares.
     */
    public function effectiveAmount(): ?int
    {
        return $this->enabled ? $this->amount : null;
    }

    /**
     * Whether data kept under the other setting is past this one: a shorter period, or any at all after
     * having none.
     */
    public function isShorterThan(self $other): bool
    {
        return $this->enabled && (! $other->enabled || $this->amount < $other->amount);
    }
}
