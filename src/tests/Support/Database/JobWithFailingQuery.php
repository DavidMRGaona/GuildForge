<?php

declare(strict_types=1);

namespace Tests\Support\Database;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * A queued job whose query fails with somebody's name and address among its values.
 */
final class JobWithFailingQuery implements ShouldQueue
{
    use Queueable;

    public const string NAME = 'Jane Example';

    public const string EMAIL = 'jane@example.test';

    public int $tries = 1;

    public function handle(): void
    {
        self::fail();
    }

    /** The id is missing: PostgreSQL answers with the whole row */
    public static function fail(): void
    {
        // In a transaction of its own, so the one of the test can go on
        DB::transaction(static fn (): bool => DB::table('users')->insert(['id' => null, 'name' => self::NAME, 'email' => self::EMAIL]));
    }
}
