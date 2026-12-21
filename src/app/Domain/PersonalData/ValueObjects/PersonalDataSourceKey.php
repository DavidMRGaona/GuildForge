<?php

declare(strict_types=1);

namespace App\Domain\PersonalData\ValueObjects;

use App\Domain\SiteBlocks\ValueObjects\SiteBlockKey;

/**
 * The key of a personal data source (core#1055): its owner (`core` or the module name) and what it
 * keeps, joined by a dot, e.g. `core.account` or `game-tables.participants`. Exports name their files
 * after it, so it never changes once offered. The rules are those of site block keys.
 */
final readonly class PersonalDataSourceKey
{
    public const int MAX_LENGTH = SiteBlockKey::MAX_LENGTH;

    public const string CORE_OWNER = SiteBlockKey::CORE_OWNER;

    private function __construct(
        public string $value,
        private string $owner,
    ) {}

    public static function tryFrom(string $key): ?self
    {
        $parsed = SiteBlockKey::tryFrom($key);

        return $parsed instanceof SiteBlockKey ? new self($parsed->value, $parsed->owner()) : null;
    }

    /** `core` or the name of the module that owns the source */
    public function owner(): string
    {
        return $this->owner;
    }
}
