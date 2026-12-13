<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Services;

use App\Application\Messaging\Services\ConversationAccessInterface;
use App\Application\Messaging\Services\MessageModerationInterface;
use App\Application\Messaging\Services\MessageReportsInterface;
use App\Domain\Messaging\Enums\EntryKind;
use App\Domain\Messaging\Enums\ReportReason;
use App\Domain\Messaging\Exceptions\ConversationNotFoundException;
use App\Domain\Messaging\Exceptions\ConversationRefusedException;
use App\Domain\Messaging\MessagingRules;
use App\Domain\Messaging\ValueObjects\ConversationId;
use App\Domain\Text\LinkedPlainText;
use App\Infrastructure\Authorization\Services\PermissionHolderFinder;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingEntryModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingParticipantModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingReportModel;
use App\Notifications\Messaging\MessageReportedNotification;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Throwable;

final readonly class MessageReports implements MessageReportsInterface
{
    public function __construct(
        private ConversationAccessInterface $access,
        private ConversationReaders $readers,
        private PermissionHolderFinder $holders,
    ) {}

    public function report(Authenticatable $reporter, string $entryId, ReportReason $reason, ?string $note): void
    {
        $reporterId = strtolower((string) $reporter->getAuthIdentifier());
        $entry = Str::isUuid($entryId) ? MessagingEntryModel::query()->find(strtolower($entryId)) : null;
        if (! $entry instanceof MessagingEntryModel || ! $this->access->canRead($reporterId, ConversationId::fromString($entry->conversation_id))) {
            throw ConversationNotFoundException::make();
        }

        if ($entry->kind !== EntryKind::Message
            || $entry->author_user_id === null
            || $entry->author_user_id === $reporterId
            || $entry->deleted_at !== null
            || $entry->hidden_at !== null) {
            throw ConversationRefusedException::because(ConversationRefusedException::NOT_REPORTABLE);
        }

        $note = $note === null ? '' : trim(LinkedPlainText::withoutInvisible($note));

        $first = DB::transaction(function () use ($entry, $reporterId, $reason, $note): bool {
            // The message's row lock: two reports of one message never both count as the first. Read
            // again under it: deleted or hidden meanwhile, there is nothing left to report
            $entry = MessagingEntryModel::query()->whereKey($entry->id)->lockForUpdate()->first();
            if (! $entry instanceof MessagingEntryModel || $entry->deleted_at !== null || $entry->hidden_at !== null) {
                throw ConversationRefusedException::because(ConversationRefusedException::NOT_REPORTABLE);
            }
            $open = MessagingReportModel::query()->where('message_id', $entry->id)->whereNull('resolution');
            if ((clone $open)->where('reporter_id', $reporterId)->exists()) {
                throw ConversationRefusedException::because(ConversationRefusedException::ALREADY_REPORTED);
            }
            $first = ! $open->exists();

            MessagingReportModel::query()->create([
                'message_id' => $entry->id,
                'message_author_id' => $entry->author_user_id,
                'reporter_id' => $reporterId,
                'reason' => $reason,
                'note' => $note === '' ? null : mb_substr($note, 0, MessagingRules::REPORT_NOTE_MAX_LENGTH),
                'context' => $this->frozenCopy($entry),
                'created_at' => Carbon::now(),
            ]);

            return $first;
        });

        $this->tellTheModeration($entry->id, (string) $entry->author_user_id, $first);
    }

    public function reportedBy(string $userId, array $entryIds): array
    {
        if ($entryIds === []) {
            return [];
        }

        return array_values(MessagingReportModel::query()
            ->where('reporter_id', strtolower($userId))
            ->whereIn('message_id', $entryIds)
            ->whereNull('resolution')
            ->pluck('message_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }

    /**
     * The message and up to three entries on each side, as they are now: number, kind, text (none for
     * one deleted or hidden), who signs and which account wrote, by reference; names are read when
     * the copy is shown. The writer lets erasing an account take its text out of every copy.
     *
     * @return list<array{number: int, kind: string, body: string|null, signer: string|null, writer: string|null, subject: string|null, reported: bool}>
     */
    private function frozenCopy(MessagingEntryModel $reported): array
    {
        $entries = MessagingEntryModel::query()
            ->where('conversation_id', $reported->conversation_id)
            ->whereBetween('number', [$reported->number - MessagingRules::REPORT_CONTEXT_ENTRIES, $reported->number + MessagingRules::REPORT_CONTEXT_ENTRIES])
            ->orderBy('number')
            ->get();
        $signers = MessagingParticipantModel::query()
            ->whereKey($entries->pluck('participant_id')->filter()->unique()->values()->all())
            ->get()
            ->keyBy('id');

        return array_values($entries->map(function (MessagingEntryModel $entry) use ($reported, $signers): array {
            $signer = $entry->participant_id === null ? null : $signers->get($entry->participant_id);
            $shown = $entry->kind === EntryKind::Message && $entry->deleted_at === null && $entry->hidden_at === null;
            $writer = $entry->author_user_id === null ? null : 'account:'.$entry->author_user_id;

            return [
                'number' => $entry->number,
                'kind' => $entry->kind->value,
                'body' => $shown ? $entry->body : null,
                // A participant row gone (left, erased) still has the account that wrote it
                'signer' => $signer instanceof MessagingParticipantModel ? (string) $this->readers->refOf($signer) : $writer,
                'writer' => $writer,
                'subject' => $entry->subject_user_id === null ? null : 'account:'.$entry->subject_user_id,
                'reported' => $entry->id === $reported->id,
            ];
        })->all());
    }

    /**
     * Whoever may moderate hears of it, after the commit; by mail only for the first open report of a
     * message. A failing notice never costs the report.
     */
    private function tellTheModeration(string $messageId, string $authorId, bool $first): void
    {
        DB::afterCommit(function () use ($messageId, $authorId, $first): void {
            try {
                Notification::send(
                    // Never the author of the message: nobody moderates their own words
                    $this->holders->usersWhoCan(MessageModerationInterface::PERMISSION)
                        ->reject(static fn ($user): bool => strtolower((string) $user->id) === $authorId),
                    new MessageReportedNotification($messageId, $first),
                );
            } catch (Throwable $exception) {
                Log::warning('The moderation could not be told about a reported private message.', [
                    'message_id' => $messageId,
                    'exception' => $exception::class,
                ]);
            }
        });
    }
}
