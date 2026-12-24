<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The links to reset a password still stored, one row per address and nothing else that says whose it is
 * (core#1204). Compared without capitals or spaces around. Neither the token nor its hash ever leaves here.
 */
final readonly class PasswordResetLinks
{
    public function forget(#[\SensitiveParameter] string $email): void
    {
        $this->of($email)->delete();
    }

    /** When the last one was asked for, null when none is stored */
    public function requestedAt(#[\SensitiveParameter] string $email): ?Carbon
    {
        $requestedAt = $this->of($email)->max('created_at');

        return is_string($requestedAt) ? Carbon::parse($requestedAt) : null;
    }

    private function of(#[\SensitiveParameter] string $email): Builder
    {
        /** @var string $table */
        $table = config('auth.passwords.users.table');

        return DB::table($table)->whereRaw('LOWER(TRIM(email)) = ?', [strtolower(trim($email))]);
    }
}
