<?php

declare(strict_types=1);

namespace App\Application\PersonalData\DTOs;

/**
 * That a source keeps something of somebody (core#1059): how many things, never which.
 */
final readonly class PersonalDataFindingDTO
{
    /**
     * @param  string|null  $notice  when the source cannot tell whose it is: what it says about it
     */
    public function __construct(
        public string $key,
        public string $label,
        public ?string $module,
        public int $records,
        public ?string $notice = null,
    ) {}
}
