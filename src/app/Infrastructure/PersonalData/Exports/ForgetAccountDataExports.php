<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Exports;

use App\Application\PersonalData\Services\DataExportsInterface;
use App\Domain\Events\UserAnonymized;
use App\Domain\Events\UserDeactivated;
use App\Domain\Events\UserPasswordChanged;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The copies of an account's data go when the account is deactivated, on its own or by the
 * administration, or anonymized (core#1058): nobody could download them any more.
 * Also when its password changes: the mail about a copy tells whoever did not ask to change it, and that
 * must take the copy, ready or being prepared, from somebody who still has a session open.
 * A failure never stops what else happens to the account: it is logged, those copies cannot be
 * downloaded any more anyway, and the hourly cleaning finishes the work in every case.
 */
final readonly class ForgetAccountDataExports
{
    public function __construct(
        private DataExportsInterface $exports,
    ) {}

    public function handle(UserDeactivated|UserAnonymized|UserPasswordChanged $event): void
    {
        try {
            // A new password keeps the requests: they still count for the one copy a day
            $event instanceof UserPasswordChanged
                ? $this->exports->withdraw($event->userId)
                : $this->exports->forget($event->userId);
        } catch (Throwable $exception) {
            Log::error('The data exports of an account could not be taken away; nobody can download them and the hourly cleaning will delete them.', ['user_id' => $event->userId, 'exception' => $exception::class]);
        }
    }
}
