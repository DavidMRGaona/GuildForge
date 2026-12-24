<?php

declare(strict_types=1);

namespace App\Application\AccountDeletion\DTOs;

use DateTimeImmutable;

/** What one daily run over the accounts nobody uses did (core#1060) */
final readonly class InactiveAccountsSweepDTO
{
    /**
     * @param  list<string>  $failedSources  personal data sources (or modules) that stopped a deletion
     */
    public function __construct(
        /** Warned that they will be deactivated */
        public int $warned = 0,
        /** The warning could not be sent: tried again on the next run */
        public int $notWarned = 0,
        public int $deactivated = 0,
        /** When the data of the first one deactivated goes; null with none */
        public ?DateTimeImmutable $firstDue = null,
        /** Modules an erasure of the ones deactivated would not cover now */
        public ModulesLeftOutDTO $modulesLeftOut = new ModulesLeftOutDTO,
        /** Their day came and they could not be deactivated: they stay in use */
        public int $failed = 0,
        public array $failedSources = [],
        /** Found out now that the warning did not arrive, or that nothing shows it did: they stay in use, and are warned again later */
        public int $unreachable = 0,
        /** Deactivated, but the mail with the link to come back may not reach them */
        public int $unmailed = 0,
        /** Their period is over, but whether they are members of the association is not known: left alone */
        public int $membershipUnknown = 0,
    ) {}

    public function withWarnings(int $warned, int $notWarned, int $membershipUnknown): self
    {
        return new self(
            $warned,
            $notWarned,
            $this->deactivated,
            $this->firstDue,
            $this->modulesLeftOut,
            $this->failed,
            $this->failedSources,
            $this->unreachable,
            $this->unmailed,
            $membershipUnknown,
        );
    }
}
