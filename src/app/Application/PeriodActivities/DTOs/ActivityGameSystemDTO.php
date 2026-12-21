<?php

declare(strict_types=1);

namespace App\Application\PeriodActivities\DTOs;

use App\Domain\Activity\ActivityIdentifierRule;
use InvalidArgumentException;

/**
 * The game system played, so games can be counted by system (core#1021): a stable id, which is what
 * consumers compare, and its name, which they show.
 */
final readonly class ActivityGameSystemDTO
{
    public string $id;

    public string $name;

    /**
     * @throws InvalidArgumentException when the id is not stable (a record's own id, never a name) or the name is blank
     */
    public function __construct(string $id, string $name)
    {
        $this->id = ActivityIdentifierRule::stableId($id) ?? throw new InvalidArgumentException('The game system of an activity needs a stable id.');
        $this->name = trim($name);

        if ($this->name === '') {
            throw new InvalidArgumentException('The game system of an activity needs a name.');
        }
    }
}
