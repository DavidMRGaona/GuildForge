<?php

declare(strict_types=1);

namespace App\Infrastructure\SiteNotifications;

use App\Application\SiteNotifications\Services\NoticesNamingPeopleInterface;
use App\Domain\Mail\Repositories\MailDigestItemRepositoryInterface;
use App\Domain\SiteNotifications\Repositories\SiteNotificationRepositoryInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final readonly class NoticesNamingPeople implements NoticesNamingPeopleInterface
{
    public function __construct(
        private SiteNotificationRepositoryInterface $notices,
        private MailDigestItemRepositoryInterface $digestItems,
    ) {}

    public function forget(array $people): void
    {
        foreach ($people as $person) {
            if (! $person->isValid()) {
                throw new InvalidArgumentException(sprintf('A person whose notices are to be forgotten has an invalid %s; nothing was forgotten.', $person->problem));
            }
        }

        if ($people === []) {
            return;
        }

        DB::transaction(function () use ($people): void {
            $this->notices->deleteNaming($people);
            $this->digestItems->deleteNaming($people);

            foreach ($people as $person) {
                $accountId = $person->accountId();

                if ($accountId !== null) {
                    $this->notices->deleteForActor($accountId);
                    $this->digestItems->deleteForActor($accountId);
                }
            }
        });
    }
}
