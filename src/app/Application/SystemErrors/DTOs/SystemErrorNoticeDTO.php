<?php

declare(strict_types=1);

namespace App\Application\SystemErrors\DTOs;

/**
 * What a notice says about one server error (core#955): never its message.
 */
final readonly class SystemErrorNoticeDTO
{
    /**
     * @param  int  $times  In a summary, how many times since the previous one; otherwise 1
     * @param  string|null  $originFile  Where it was thrown, when outside the site's own code
     */
    public function __construct(
        public string $exceptionClass,
        public string $module,
        public string $file,
        public int $line,
        public int $times = 1,
        public int $total = 1,
        public ?string $originFile = null,
        public ?int $originLine = null,
    ) {}
}
