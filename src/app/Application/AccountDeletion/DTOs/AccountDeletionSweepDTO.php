<?php

declare(strict_types=1);

namespace App\Application\AccountDeletion\DTOs;

/** What one daily run did (core#1057) */
final readonly class AccountDeletionSweepDTO
{
    /**
     * @param  list<string>  $failedSources  personal data sources (or modules) that stopped an erasure
     */
    public function __construct(
        public int $completed,
        public int $failed,
        public array $failedSources = [],
        /** Modules that did not follow in the accounts completed */
        public ModulesLeftOutDTO $modulesLeftOut = new ModulesLeftOutDTO,
    ) {}
}
