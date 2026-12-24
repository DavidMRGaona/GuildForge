<?php

declare(strict_types=1);

namespace App\Application\AccountDeletion\DTOs;

/** What came of anonymizing the accounts whose day had come, in one run */
final readonly class AccountErasuresDTO
{
    /**
     * @param  list<string>  $failedSources  personal data sources (or modules) that stopped an erasure
     * @param  list<DataToReviewDTO>  $toReview  what somebody has to look into in the accounts completed (core#1272)
     */
    public function __construct(
        public int $completed = 0,
        /** They stay as they were, for the next run */
        public int $failed = 0,
        public array $failedSources = [],
        /** How many of the ones completed left data: in modules that did not follow, or to be reviewed */
        public int $leavingData = 0,
        /** Modules that did not follow in the accounts completed */
        public ModulesLeftOutDTO $modulesLeftOut = new ModulesLeftOutDTO,
        public array $toReview = [],
    ) {}
}
