<?php

declare(strict_types=1);

namespace App\Application\PersonalData\DTOs;

/**
 * That a source keeps something of somebody (core#1059): how many things, never which.
 */
final readonly class PersonalDataFindingDTO
{
    /**
     * @param  string|null  $notice  when the source cannot tell whose it is: what it says about it, to the person too
     * @param  string|null  $forStaff  then, what only whoever answers the request reads (core#1165)
     */
    public function __construct(
        public string $key,
        public string $label,
        public ?string $module,
        public int $records,
        public ?string $notice = null,
        public ?string $forStaff = null,
    ) {}
}
