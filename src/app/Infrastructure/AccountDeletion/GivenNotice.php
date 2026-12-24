<?php

declare(strict_types=1);

namespace App\Infrastructure\AccountDeletion;

/** A notice to the administration that left (core#1265), and what will tell later whether it arrived */
final readonly class GivenNotice
{
    /**
     * @param  list<string>  $mails  rows of the mail log with the mails that left
     */
    public function __construct(
        public array $mails,
        /** Somebody who gets these notices only in the bell has it there: nothing else to wait for */
        public bool $arrived,
    ) {}
}
