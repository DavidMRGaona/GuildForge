<?php

declare(strict_types=1);

namespace App\Application\Legal\DTOs;

use App\Domain\Legal\Enums\LegalDatumPlaceKind;

/**
 * A phrase of the old versions of one legal page that says a datum, and every version where it reads the same
 * (core#1286). It is for the screen: never stored nor logged.
 */
final readonly class LegalDatumGroupDTO
{
    public function __construct(
        public string $id,
        /** Slug of the page */
        public string $page,
        public LegalDatumPlaceKind $kind,
        public string $before,
        /** Exactly what is taken out. For a link, its address (a part of it, when it is very long) */
        public string $match,
        public string $after,
        /** What the link says, when it is an address that goes */
        public ?string $linkText,
        /** The same phrase as written, with its labels, when it does not read the same */
        public ?string $asWritten,
        /** `written` or `shown` when only one of the two texts of the versions says it there */
        public ?string $onlyIn,
        /** Whether it is the latest version of its page, which is never covered */
        public bool $latest,
        /** @var array<string, array{at: \DateTimeImmutable, places: list<string>}> version id to its moment and the fingerprints of its places */
        public array $versions,
    ) {}

    public function canBeCovered(): bool
    {
        return ! $this->latest && $this->kind->canBeCovered();
    }

    public function places(): int
    {
        return array_sum(array_map(static fn (array $version): int => count($version['places']), $this->versions));
    }
}
