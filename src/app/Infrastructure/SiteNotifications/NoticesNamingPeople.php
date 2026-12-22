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
        $accounts = [];
        $records = [];

        foreach ($people as $person) {
            if ($person->isAbsent()) {
                continue;
            }

            if (! $person->isValid()) {
                throw new InvalidArgumentException(sprintf('A person whose notices are to be forgotten has an invalid %s; nothing was forgotten.', $person->problem));
            }

            $accountId = $person->accountId();

            if ($accountId === null) {
                $records[] = $person;
            } else {
                $accounts[$accountId] = $accountId;
            }
        }

        if ($records === [] && $accounts === []) {
            return;
        }

        // Lines first and notices after, the same order in every call, so two at once seldom wait for
        // each other. In each call only: another source may forget more lines later in one erasure
        DB::transaction(function () use ($records, $accounts): void {
            $this->digestItems->deleteNaming($records);
            array_walk($accounts, fn (string $accountId) => $this->digestItems->deleteForActor($accountId));
            $this->notices->deleteNaming($records);
            array_walk($accounts, fn (string $accountId) => $this->notices->deleteForActor($accountId));
        });
    }
}
