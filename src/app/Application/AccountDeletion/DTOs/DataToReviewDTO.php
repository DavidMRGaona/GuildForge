<?php

declare(strict_types=1);

namespace App\Application\AccountDeletion\DTOs;

/**
 * What one source left untouched for somebody to look into (PersonalDataErasureDTO::needsReview()) in the
 * accounts erased by one run (core#1272). Never whose it was, nor the reason, which each module writes.
 */
final readonly class DataToReviewDTO
{
    public function __construct(
        /** Key of the source, for the log */
        public string $source,
        /** The name people read */
        public string $label,
        /** In how many of those accounts */
        public int $accounts,
    ) {}
}
