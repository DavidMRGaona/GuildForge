<?php

declare(strict_types=1);

namespace App\Application\AccountDeletion\DTOs;

use DateTimeImmutable;

/** What one daily run over the accounts the administration deactivated did (core#1265) */
final readonly class DeactivatedAccountsSweepDTO
{
    /**
     * @param  list<string>  $failedSources  personal data sources (or modules) that stopped an erasure
     */
    public function __construct(
        /** About to be anonymized, and the administration was told now */
        public int $told = 0,
        /** The first day any of those may be anonymized from; null with none */
        public ?DateTimeImmutable $firstErasesAt = null,
        /** About to be anonymized, but the notice reached nobody: tried again on the next run */
        public int $notTold = 0,
        public int $anonymized = 0,
        /** Their day came and they could not be anonymized: they stay as they were */
        public int $failed = 0,
        public array $failedSources = [],
    ) {}
}
