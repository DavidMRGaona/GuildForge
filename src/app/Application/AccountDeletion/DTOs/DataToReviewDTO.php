<?php

declare(strict_types=1);

namespace App\Application\AccountDeletion\DTOs;

/**
 * What one source left for somebody to look into (PersonalDataErasureDTO::needsReview()) in the accounts
 * erased by one run (core#1272). Never whose it was, nor the reason, which each module writes.
 */
final class DataToReviewDTO
{
    /**
     * The rest was erased (core#1381); otherwise nobody touched anything. Not in the constructor: one queued
     * by a version that did not have it comes back with this value, not without any.
     */
    public private(set) bool $restErased = false;

    public function __construct(
        /** Key of the source, for the log */
        public readonly string $source,
        /** The name people read */
        public readonly string $label,
        /** In how many of those accounts */
        public readonly int $accounts,
    ) {}

    /** The same, saying whether the rest was erased */
    public function withRestErased(bool $restErased): self
    {
        $kept = clone $this;
        $kept->restErased = $restErased;

        return $kept;
    }
}
