<?php

declare(strict_types=1);

namespace App\Application\Legal\DTOs;

use DateTimeImmutable;

/**
 * What the last check of the applied privacy policy found (core#1287).
 */
final readonly class PolicyReviewDTO
{
    /**
     * @param  list<PolicyChangeDTO>  $changes  what the applied policy no longer fits. Empty when it fits, or nobody has checked
     * @param  DateTimeImmutable|null  $checkedAt  the last time it could be checked
     * @param  DateTimeImmutable|null  $keptAt  when somebody chose to keep the applied one, if that holds for every change there is
     * @param  bool  $sameText  the policy that would come out reads the same as the applied one, so there is nothing to apply
     */
    public function __construct(
        public array $changes = [],
        public ?DateTimeImmutable $checkedAt = null,
        public ?DateTimeImmutable $keptAt = null,
        public bool $sameText = false,
    ) {}

    public function hasNotice(): bool
    {
        return $this->changes !== [] && ! $this->keptAt instanceof DateTimeImmutable;
    }

    /**
     * Of the changes a person is shown before they keep the applied policy.
     */
    public function fingerprint(): string
    {
        return hash('sha256', implode("\n", array_map(static fn (PolicyChangeDTO $change): string => $change->key(), $this->changes)));
    }
}
