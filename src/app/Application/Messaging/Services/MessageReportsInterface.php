<?php

declare(strict_types=1);

namespace App\Application\Messaging\Services;

use App\Domain\Messaging\Enums\ReportReason;
use App\Domain\Messaging\Exceptions\ConversationNotFoundException;
use App\Domain\Messaging\Exceptions\ConversationRefusedException;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Reporting a private message (core#906): a reader, about somebody else's message that is shown. The
 * moderation gets a frozen copy (the message and up to three entries on each side), never the
 * conversation itself.
 */
interface MessageReportsInterface
{
    /**
     * @throws ConversationNotFoundException When the person does not read the message's conversation.
     * @throws ConversationRefusedException With reason not_reportable or already_reported.
     */
    public function report(Authenticatable $reporter, string $entryId, ReportReason $reason, ?string $note): void;

    /**
     * Which of the entries the person has an open report about.
     *
     * @param  list<string>  $entryIds
     * @return list<string>
     */
    public function reportedBy(string $userId, array $entryIds): array;
}
