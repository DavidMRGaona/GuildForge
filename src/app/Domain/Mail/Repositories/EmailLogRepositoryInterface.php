<?php

declare(strict_types=1);

namespace App\Domain\Mail\Repositories;

use App\Domain\Mail\Entities\EmailLog;
use App\Domain\Mail\Enums\EmailStatus;
use Illuminate\Support\Collection;

interface EmailLogRepositoryInterface
{
    public function save(EmailLog $emailLog): void;

    /**
     * @return Collection<int, EmailLog>
     */
    public function findByDateRange(\DateTimeInterface $from, \DateTimeInterface $to): Collection;

    public function countByStatusSince(EmailStatus $status, \DateTimeInterface $since): int;

    /**
     * The mails the provider took to deliver, those that bounced or were reported later included.
     */
    public function countTakenByProviderSince(\DateTimeInterface $since): int;

    /**
     * @return Collection<int, EmailLog>
     */
    public function getRecentFailed(int $limit = 10): Collection;

    /**
     * Marks what the provider told about a mail it took under that identifier, only for the recipients
     * it names. A mail with a single recipient is marked whatever the address says: the provider may
     * name the one it was forwarded to. A complaint is never undone by what is told
     * later, nor a bounce by a failure.
     *
     * @param  list<string>  $recipients
     */
    public function updateStatusByMessageId(string $messageId, EmailStatus $status, array $recipients, ?string $errorMessage = null): void;
}
