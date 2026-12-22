<?php

declare(strict_types=1);

namespace App\Application\PeriodActivities\DTOs;

use App\Domain\Activity\ActivityIdentifierRule;
use App\Domain\PeriodActivities\Exceptions\InvalidPeriodActivityException;
use App\Domain\PeriodActivities\PeriodActivityRule;

/**
 * The game system played, so games can be counted by system (core#1021): a stable id, which is what
 * consumers compare, and its name, which they show.
 */
final readonly class ActivityGameSystemDTO
{
    public string $id;

    public string $name;

    /**
     * @throws InvalidPeriodActivityException when the id is not stable (a record's own id, never a name) or the name is blank
     */
    public function __construct(string $id, string $name)
    {
        $this->id = ActivityIdentifierRule::stableId($id) ?? throw InvalidPeriodActivityException::breaking(PeriodActivityRule::UnstableGameSystemId);
        $this->name = trim($name);

        if ($this->name === '') {
            throw InvalidPeriodActivityException::breaking(PeriodActivityRule::BlankGameSystemName);
        }
    }
}
