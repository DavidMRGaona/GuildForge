<?php

declare(strict_types=1);

namespace App\Application\Legal\DTOs;

/**
 * What the site measures of its own use, as far as the privacy policy has to say it (core#1306): whether
 * it measures at all and, if so, which optional parts are on. The privacy policy it is assembled for only
 * carries the section of statistics, and each of these lines, when they are.
 */
final readonly class UsageMeasurementDTO
{
    public function __construct(
        public bool $measured = false,
        /** Session replays and heatmaps on some public pages */
        public bool $heatmaps = false,
        public bool $errors = false,
        /** The panel is measured too, on its own website */
        public bool $panel = false,
    ) {}
}
