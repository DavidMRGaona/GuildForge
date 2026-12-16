<?php

declare(strict_types=1);

namespace App\Infrastructure\SystemErrors;

use Illuminate\Support\Carbon;
use Throwable;

/**
 * After the recorder failed to write, nothing is written for SECONDS (core#955): a database that does
 * not answer would otherwise cost every failing request another connect timeout, and a flood of
 * errors would keep opening sessions while the database refuses them.
 *
 * The mark lives in this process and in a file of its own, never in the cache or the database, which
 * may be the very thing that failed (the default cache store is the database). A file every process
 * of the installation shares reaches PHP-FPM, where nothing outlives a request. Without a file (tests)
 * it lasts for this process only. Reading or writing the file never throws.
 */
final class SystemErrorPause
{
    public const int SECONDS = 30;

    /** Until when, as a Unix timestamp; 0 when not paused in this process */
    private int $until = 0;

    public function __construct(
        private readonly ?string $file,
    ) {}

    public function isPaused(): bool
    {
        $now = Carbon::now()->getTimestamp();
        if ($this->until > $now) {
            return true;
        }

        $until = $this->readFile();
        if ($until > $now) {
            $this->until = $until;

            return true;
        }

        return false;
    }

    public function pause(): void
    {
        $this->until = Carbon::now()->getTimestamp() + self::SECONDS;

        if ($this->file === null) {
            return;
        }

        try {
            @file_put_contents($this->file, (string) $this->until, LOCK_EX);
        } catch (Throwable) {
            // Then only this process pauses
        }
    }

    private function readFile(): int
    {
        if ($this->file === null) {
            return 0;
        }

        try {
            $contents = @file_get_contents($this->file);
        } catch (Throwable) {
            return 0;
        }

        return is_string($contents) && ctype_digit(trim($contents)) ? (int) trim($contents) : 0;
    }
}
