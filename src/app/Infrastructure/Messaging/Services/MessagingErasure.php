<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Services;

use App\Application\Messaging\Services\MessagingErasureInterface;
use App\Domain\Messaging\Enums\ConversationKind;
use App\Domain\Messaging\Enums\EntryKind;
use App\Domain\Messaging\Enums\ParticipantKind;
use App\Domain\Messaging\ValueObjects\ConversationId;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingConversationModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingEntryModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingReportModel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Runs inside the anonymization's transaction (UserService), so a failure leaves everything as it
 * was. Every message the account wrote, in any conversation and also as a member of a party, loses
 * its text; it leaves each free conversation (others see «Una cuenta eliminada ha salido»); a
 * context conversation where it was a participant account (the other side of a module's thing) is
 * deleted whole; its reads, starts, blocks (made and received) and preference go.
 */
final readonly class MessagingErasure implements MessagingErasureInterface
{
    public function __construct(
        private PrivateMessages $messages,
        private MessagingReads $reads,
        private MessagingBlocks $blocks,
        private ConversationService $conversations,
        private MessagingRestrictions $restrictions,
    ) {}

    public function forget(string $userId): void
    {
        $userId = strtolower($userId);

        DB::transaction(function () use ($userId): void {
            MessagingEntryModel::query()
                ->where('author_user_id', $userId)
                ->where('kind', EntryKind::Message->value)
                ->whereNull('deleted_at')
                ->update(['body' => null, 'deleted_at' => Carbon::now()]);
            // Hidden ones too lose their text, if any was left, and why they were hidden
            MessagingEntryModel::query()
                ->where('author_user_id', $userId)
                ->where(static fn ($entries) => $entries->whereNotNull('body')->orWhereNotNull('hidden_reason'))
                ->update(['body' => null, 'hidden_reason' => null]);

            $conversations = DB::table('messaging_participants as p')
                ->join('messaging_conversations as c', 'c.id', '=', 'p.conversation_id')
                ->where('p.kind', ParticipantKind::Account->value)
                ->where('p.user_id', $userId)
                ->get(['c.id', 'c.kind']);

            foreach ($conversations as $conversation) {
                // A module's conversation where the account was the other side goes whole, notices included
                if ($conversation->kind === ConversationKind::Context->value) {
                    $row = MessagingConversationModel::query()->find($conversation->id);
                    if ($row instanceof MessagingConversationModel) {
                        $this->conversations->delete($row);
                    }

                    continue;
                }

                $this->messages->leaveAs($userId, ConversationId::fromString((string) $conversation->id));
            }

            $this->reads->forgetUser($userId);
            DB::table('messaging_starts')->where('user_id', $userId)->delete();
            // Blocks made and received, and «Quién puede escribirme» (core#903)
            $this->blocks->forget($userId);
            DB::table('messaging_preferences')->where('user_id', $userId)->delete();
            // Reports it made, and reports about its messages: their frozen copy holds its text (core#906)
            MessagingReportModel::query()
                ->where(static fn ($reports) => $reports->where('reporter_id', $userId)->orWhere('message_author_id', $userId))
                ->delete();
            $this->restrictions->forget($userId);
            $this->scrubOtherCopies($userId);
        });
    }

    /**
     * Other reports may hold its words as entries around the reported message: they lose the text
     * it wrote, the reported one included when a party signed it.
     */
    private function scrubOtherCopies(string $userId): void
    {
        $ref = 'account:'.$userId;
        MessagingReportModel::query()
            ->whereRaw('CAST(context AS TEXT) LIKE ?', ['%'.$ref.'%'])
            ->get()
            ->each(static function (MessagingReportModel $report) use ($ref): void {
                $context = array_map(static fn (array $entry): array => ($entry['writer'] ?? $entry['signer'] ?? null) === $ref
                    ? [...$entry, 'body' => null]
                    : $entry, $report->context ?? []);
                $report->forceFill(['context' => $context])->save();
            });
    }
}
