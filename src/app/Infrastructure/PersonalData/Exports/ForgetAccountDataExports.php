<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Exports;

use App\Application\PersonalData\Services\DataExportsInterface;
use App\Domain\Events\UserAnonymized;
use App\Domain\Events\UserDeactivated;

/**
 * The copies of an account's data go when the account is deactivated, on its own or by the
 * administration, or anonymized (core#1058): nobody could download them any more.
 */
final readonly class ForgetAccountDataExports
{
    public function __construct(
        private DataExportsInterface $exports,
    ) {}

    public function handle(UserDeactivated|UserAnonymized $event): void
    {
        $this->exports->forget($event->userId);
    }
}
