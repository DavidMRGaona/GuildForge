<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Services;

use App\Application\Authorization\Services\RoleGrantPolicy;
use App\Application\Messaging\DTOs\ReportedCopyDTO;
use App\Application\Messaging\Services\MessageModerationInterface;
use App\Application\SiteNotifications\Services\SiteNotificationServiceInterface;
use App\Domain\Messaging\Enums\EntryKind;
use App\Domain\Messaging\Enums\ParticipantKind;
use App\Domain\Messaging\Enums\ReportResolution;
use App\Domain\Messaging\MessagingRules;
use App\Domain\Messaging\ValueObjects\ParticipantRef;
use App\Domain\Profiles\PublicName;
use App\Infrastructure\Mail\Preferences\CoreMailCategories;
use App\Infrastructure\Messaging\Realtime\MessagingRealtime;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingEntryModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingReportModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Notifications\Messaging\MessageReportedNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

final readonly class MessageModeration implements MessageModerationInterface
{
    public function __construct(
        private ConversationParties $parties,
        private MessagingRestrictions $restrictions,
        private SiteNotificationServiceInterface $notices,
        private RoleGrantPolicy $grants,
        private MessagingRealtime $realtime,
    ) {}

    public function copy(string $reportId): ?ReportedCopyDTO
    {
        $report = $this->find($reportId);
        if (! $report instanceof MessagingReportModel) {
            return null;
        }

        $context = $report->context ?? [];
        $accounts = [];
        foreach ($context as $entry) {
            foreach ([$entry['signer'] ?? null, $entry['subject'] ?? null] as $ref) {
                $parsed = is_string($ref) ? ParticipantRef::tryFromString($ref) : null;
                if ($parsed instanceof ParticipantRef && $parsed->isAccount()) {
                    $accounts[] = $parsed->id;
                }
            }
        }
        if ($report->message_author_id !== null) {
            $accounts[] = $report->message_author_id;
        }
        $names = UserModel::query()->withTrashed()->whereKey(array_values(array_unique($accounts)))->get(['id', 'display_name', 'anonymized_at'])
            ->mapWithKeys(static fn (UserModel $user): array => [strtolower((string) $user->id) => $user->anonymized_at === null && ! PublicName::isMissing($user->display_name) ? (string) $user->display_name : (string) __('messaging.people.erased')])
            ->all();

        $signedAs = null;
        $entries = [];
        foreach ($context as $entry) {
            $signer = $this->nameOf($entry['signer'] ?? null, $names);
            if (($entry['reported'] ?? false) === true && is_string($entry['signer'] ?? null) && str_starts_with((string) $entry['signer'], 'party:')) {
                $signedAs = $signer;
            }
            $entries[] = [
                'number' => is_int($entry['number'] ?? null) ? $entry['number'] : 0,
                'kind' => is_string($entry['kind'] ?? null) ? $entry['kind'] : EntryKind::Message->value,
                'signer' => $signer,
                'subject' => $this->nameOf($entry['subject'] ?? null, $names),
                'text' => isset($entry['body']) && is_string($entry['body']) ? $entry['body'] : null,
                'reported' => ($entry['reported'] ?? false) === true,
            ];
        }

        return new ReportedCopyDTO(
            entries: $entries,
            reason: (string) __('messaging.reports.reasons.'.$report->reason->value),
            note: $report->note,
            authorId: $report->message_author_id,
            authorName: $report->message_author_id === null ? null : ($names[strtolower($report->message_author_id)] ?? (string) __('messaging.people.erased')),
            signedAs: $signedAs,
        );
    }

    public function hide(string $actorId, string $reportId, string $reason): bool
    {
        $report = $this->findFor($actorId, $reportId);
        if (! $report instanceof MessagingReportModel || $report->resolution !== null || $report->message_id === null) {
            return false;
        }

        $messageId = $report->message_id;
        $resolution = ['resolution' => ReportResolution::Hidden->value, 'resolved_by' => $actorId, 'resolved_at' => Carbon::now()];
        $done = DB::transaction(function () use ($report, $messageId, $resolution, $reason): bool {
            // Only while it is still open: another moderator may have answered it meanwhile
            if (MessagingReportModel::query()->whereKey($report->id)->whereNull('resolution')->update($resolution) === 0) {
                return false;
            }
            MessagingEntryModel::query()->whereKey($messageId)->update([
                'body' => null,
                'hidden_at' => Carbon::now(),
                'hidden_reason' => mb_substr(trim($reason), 0, MessagingRules::REPORT_NOTE_MAX_LENGTH),
            ]);
            // Every other open report of that message is answered at once
            MessagingReportModel::query()->where('message_id', $messageId)->whereNull('resolution')->update($resolution);

            return true;
        });
        if (! $done) {
            return false;
        }

        $this->resolveNotices($messageId);
        $entry = MessagingEntryModel::query()->find($messageId, ['conversation_id', 'number']);
        if ($entry instanceof MessagingEntryModel) {
            $this->realtime->entryChanged($entry->conversation_id, $entry->number);
        }
        Log::info('A reported private message was hidden.', ['actor_id' => $actorId, 'report_id' => $report->id]);

        return true;
    }

    public function dismiss(string $actorId, string $reportId): bool
    {
        $report = $this->findFor($actorId, $reportId);
        if (! $report instanceof MessagingReportModel || $report->resolution !== null) {
            return false;
        }

        // Only while it is still open: a hide that won the race is never turned into «no action»
        $answered = MessagingReportModel::query()->whereKey($report->id)->whereNull('resolution')
            ->update(['resolution' => ReportResolution::NoAction->value, 'resolved_by' => $actorId, 'resolved_at' => Carbon::now()]);
        if ($answered === 0) {
            return false;
        }

        // The queue's notice is read once nothing about that message is waiting
        if ($report->message_id !== null && ! MessagingReportModel::query()->where('message_id', $report->message_id)->whereNull('resolution')->exists()) {
            $this->resolveNotices($report->message_id);
        }
        Log::info('A private message report was resolved without action.', ['actor_id' => $actorId, 'report_id' => $report->id]);

        return true;
    }

    public function restrict(string $actorId, string $reportId, int $days, string $reason): bool
    {
        $report = $this->findFor($actorId, $reportId);
        $authorId = $report?->message_author_id;
        if ($authorId === null || ! $this->mayRestrict($actorId, $authorId)) {
            return false;
        }

        $this->restrictions->restrict($authorId, $days, $actorId, $reason);
        Log::info('Private messages were withdrawn from an account.', ['actor_id' => $actorId, 'report_id' => $report->id, 'user_id' => $authorId]);

        return true;
    }

    /**
     * Whether the moderator may withdraw messages from that account: the rule of every other panel
     * action on an account (only somebody whose permissions cover the target's; an administrator
     * only by an administrator). Fails closed.
     */
    public function mayRestrict(string $actorId, string $authorId): bool
    {
        try {
            $actor = UserModel::query()->find(strtolower($actorId));
            $author = UserModel::query()->withTrashed()->find(strtolower($authorId));

            return $actor instanceof UserModel && $author instanceof UserModel && $this->grants->canManageAccount($actor, $author);
        } catch (Throwable $exception) {
            Log::warning('Whether private messages may be withdrawn could not be decided.', ['exception' => $exception::class]);

            return false;
        }
    }

    /**
     * @param  array<string, string>  $names
     */
    private function nameOf(mixed $ref, array $names): ?string
    {
        $parsed = is_string($ref) ? ParticipantRef::tryFromString($ref) : null;
        if (! $parsed instanceof ParticipantRef) {
            return null;
        }

        if ($parsed->kind === ParticipantKind::Account) {
            return $names[$parsed->id] ?? (string) __('messaging.people.erased');
        }

        return $this->parties->label((string) $parsed->partyType, $parsed->id) ?? (string) __('messaging.context.party_unavailable');
    }

    private function resolveNotices(string $messageId): void
    {
        try {
            $this->notices->resolveSubject(CoreMailCategories::MESSAGE_REPORTS, MessageReportedNotification::SUBJECT_TYPE, $messageId);
        } catch (Throwable $exception) {
            Log::warning('The notices of a resolved private message report could not be marked read.', ['exception' => $exception::class]);
        }
    }

    private function find(string $reportId): ?MessagingReportModel
    {
        return Str::isUuid($reportId) ? MessagingReportModel::query()->find(strtolower($reportId)) : null;
    }

    /** Nobody moderates their own words: a report about the actor's message is not theirs to answer. */
    private function findFor(string $actorId, string $reportId): ?MessagingReportModel
    {
        $report = $this->find($reportId);

        return $report instanceof MessagingReportModel && $report->message_author_id !== strtolower($actorId) ? $report : null;
    }
}
