<?php

declare(strict_types=1);

namespace App\Application\PeriodActivities\DTOs;

use App\Domain\Activity\ActivityIdentifierRule;
use App\Domain\PeriodActivities\Exceptions\InvalidPeriodActivityException;
use App\Domain\PeriodActivities\PeriodActivityRule;

/**
 * The campaign a session belongs to, so its sessions can be grouped (core#1021): a stable id, which
 * is what consumers compare, and its title, which they show.
 */
final readonly class ActivityCampaignDTO
{
    public string $id;

    public string $title;

    /**
     * @throws InvalidPeriodActivityException when the id is not stable (a record's own id, never a name) or the title is blank
     */
    public function __construct(string $id, string $title)
    {
        $this->id = ActivityIdentifierRule::stableId($id) ?? throw InvalidPeriodActivityException::breaking(PeriodActivityRule::UnstableCampaignId);
        $this->title = trim($title);

        if ($this->title === '') {
            throw InvalidPeriodActivityException::breaking(PeriodActivityRule::BlankCampaignTitle);
        }
    }
}
