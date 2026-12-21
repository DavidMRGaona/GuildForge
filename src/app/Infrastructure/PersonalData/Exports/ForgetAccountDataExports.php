<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Exports;

use App\Application\PersonalData\Services\DataExportsInterface;
use App\Domain\Events\UserAnonymized;
use App\Domain\Events\UserDeactivated;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The copies of an account's data go when the account is deactivated, on its own or by the
 * administration, or anonymized (core#1058): nobody could download them any more.
 * A failure never stops what else happens to the account: it is logged, and the hourly cleaning takes
 * the copies of accounts no longer active.
 */
final readonly class ForgetAccountDataExports
{
    public function __construct(
        private DataExportsInterface $exports,
    ) {}

    public function handle(UserDeactivated|UserAnonymized $event): void
    {
        try {
            $this->exports->forget($event->userId);
        } catch (Throwable $exception) {
            Log::error('The data exports of an account could not be deleted; the hourly cleaning will.', ['user_id' => $event->userId, 'exception' => $exception::class]);
        }
    }
}
