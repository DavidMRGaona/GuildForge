<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Sources;

use App\Application\Services\TimezoneServiceInterface;
use DateTimeInterface;

/**
 * How the core's personal data sources write values (core#1055): instants as ISO 8601 for the JSON
 * file and in the display zone for the readable page, yes and no in words.
 */
final readonly class PersonalDataValues
{
    public function __construct(private TimezoneServiceInterface $timezone) {}

    public function iso(?DateTimeInterface $instant): ?string
    {
        return $this->timezone->iso($instant);
    }

    public function when(?DateTimeInterface $instant): string
    {
        return $instant instanceof DateTimeInterface ? $this->timezone->format($instant) : __('personal_data.values.none');
    }

    public function yesNo(bool $value): string
    {
        return __($value ? 'personal_data.values.yes' : 'personal_data.values.no');
    }

    public function text(?string $value): string
    {
        return $value === null || $value === '' ? __('personal_data.values.none') : $value;
    }
}
