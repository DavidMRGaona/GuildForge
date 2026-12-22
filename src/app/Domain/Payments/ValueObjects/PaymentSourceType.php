<?php

declare(strict_types=1);

namespace App\Domain\Payments\ValueObjects;

use App\Domain\SiteBlocks\ValueObjects\SiteBlockKey;

/**
 * The type of a payment source (core#1024): its owner (`core` or the module name) and what is paid,
 * joined by a dot, e.g. `memberships.fee`. Consumers store it next to every payment they keep, so it
 * never changes once offered. The rules are those of site block keys.
 */
final readonly class PaymentSourceType
{
    public const int MAX_LENGTH = SiteBlockKey::MAX_LENGTH;

    public const string CORE_OWNER = SiteBlockKey::CORE_OWNER;

    private function __construct(
        public string $value,
        private string $owner,
    ) {}

    public static function tryFrom(string $type): ?self
    {
        $parsed = SiteBlockKey::tryFrom($type);

        return $parsed instanceof SiteBlockKey ? new self($parsed->value, $parsed->owner()) : null;
    }

    /** `core` or the name of the module that owns the source */
    public function owner(): string
    {
        return $this->owner;
    }
}
