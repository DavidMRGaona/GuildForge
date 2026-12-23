<?php

declare(strict_types=1);

namespace App\Domain\AnnouncedContent\ValueObjects;

use App\Domain\SiteBlocks\ValueObjects\SiteBlockKey;

/**
 * The type of an announced content source (core#1169): its owner (`core` or the module name) and
 * what it announces, joined by a dot, e.g. `forum.discussion`. It travels in the event that announces
 * something and in the queued jobs that send it, so it never changes once offered. The rules are
 * those of site block keys: one rule for both.
 */
final readonly class AnnouncedContentType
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
