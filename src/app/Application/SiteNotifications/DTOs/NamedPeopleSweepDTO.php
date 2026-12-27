<?php

declare(strict_types=1);

namespace App\Application\SiteNotifications\DTOs;

/**
 * What going over the people named by every stored notice found (core#1216).
 */
final readonly class NamedPeopleSweepDTO
{
    /**
     * @param  int  $forgotten  records that are nobody any more, whose notices went
     * @param  list<string>  $failed  types, or modules, that could not be asked: tried again next time
     */
    public function __construct(
        public int $forgotten,
        public array $failed,
    ) {}
}
