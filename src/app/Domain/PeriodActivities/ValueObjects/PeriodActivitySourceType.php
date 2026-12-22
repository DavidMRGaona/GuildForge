<?php

declare(strict_types=1);

namespace App\Domain\PeriodActivities\ValueObjects;

use App\Domain\SiteBlocks\ValueObjects\SiteBlockKey;

/**
 * The type of a period activity source (core#1021): its owner (`core` or the module name) and what
 * it reports, joined by a dot, e.g. `core.event` or `game-tables.campaign_session`. Consumers store
 * it next to each activity, so it never changes once offered. The rules are those of site block
 * keys: one rule for both.
 */
final readonly class PeriodActivitySourceType
{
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
