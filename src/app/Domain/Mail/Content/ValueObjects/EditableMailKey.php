<?php

declare(strict_types=1);

namespace App\Domain\Mail\Content\ValueObjects;

use App\Domain\SiteBlocks\ValueObjects\SiteBlockKey;

/**
 * The key of an editable mail: its owner (`core` or the module name) and its name, joined by a dot,
 * e.g. `core.welcome` or `memberships.membership_expiring` (core#1005). It names the stored content,
 * so it never changes once offered. The rules are those of site block keys.
 */
final readonly class EditableMailKey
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

    /** `core` or the name of the module that owns the mail */
    public function owner(): string
    {
        return $this->owner;
    }
}
