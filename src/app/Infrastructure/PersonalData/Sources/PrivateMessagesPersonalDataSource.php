<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Sources;

use App\Application\Messaging\Services\MessagingErasureInterface;
use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Domain\Messaging\Enums\EntryKind;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingEntryModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingRestrictionModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Private messages the person wrote (core#1055, core#902), never what others wrote to them: those
 * are the other people's data. Also who may write to them, whom they blocked (by public name) and
 * the reports they made (reason and note, never the copy of the conversation), and what the moderation decided
 * about them, with the reasons written for them to read (core#1317). A withdrawal from before those were told
 * says that it has a reason, never which: it was a note of the moderation and may name whoever reported.
 *
 * Erasing is MessagingErasureInterface::forget(): the text goes, the account leaves every conversation, its
 * blocks, reports, limits and reasons go.
 */
final class PrivateMessagesPersonalDataSource extends AccountScopedPersonalDataSource
{
    public function __construct(
        private readonly MessagingErasureInterface $messaging,
        private readonly PersonalDataValues $values,
    ) {}

    public function key(): string
    {
        return 'core.private-messages';
    }

    public function label(): string
    {
        return __('personal_data.sources.private_messages.label');
    }

    public function describe(): array
    {
        return [
            new PersonalDataCategoryDTO(
                __('personal_data.sources.private_messages.categories.messages'),
                __('personal_data.sources.private_messages.categories.messages_purpose'),
                PersonalDataLegalBasis::Contract,
            ),
            new PersonalDataCategoryDTO(
                __('personal_data.sources.private_messages.categories.reports'),
                __('personal_data.sources.private_messages.categories.reports_purpose'),
                PersonalDataLegalBasis::LegitimateInterests,
            ),
            new PersonalDataCategoryDTO(
                __('personal_data.sources.private_messages.categories.moderation'),
                __('personal_data.sources.private_messages.categories.moderation_purpose'),
                PersonalDataLegalBasis::LegitimateInterests,
            ),
        ];
    }

    protected function exportForAccount(string $userId): PersonalDataExportDTO
    {
        $field = static fn (string $name): string => __('personal_data.sources.private_messages.fields.'.$name);
        $data = ['messages' => [], 'who_can_write' => null, 'blocks' => [], 'reports' => [], 'hidden_messages' => [], 'withdrawals' => []];
        $records = [];

        $entries = MessagingEntryModel::query()
            ->where('author_user_id', $userId)
            ->where('kind', EntryKind::Message->value)
            ->whereNotNull('body')
            ->orderBy('created_at')
            ->orderBy('number')
            ->get();

        /** @var array<string, string|null> $titles */
        $titles = $entries->isEmpty() ? [] : DB::table('messaging_conversations')
            ->whereIn('id', $entries->pluck('conversation_id')->unique()->values()->all())
            ->pluck('title', 'id')
            ->all();

        foreach ($entries as $entry) {
            $title = $titles[$entry->conversation_id] ?? null;
            $data['messages'][] = [
                'conversation_id' => $entry->conversation_id,
                'conversation_title' => $title,
                'number' => $entry->number,
                'body' => $entry->body,
                'created_at' => $this->values->iso($entry->created_at),
            ];
            $records[] = new PersonalDataRecordDTO(__('personal_data.sources.private_messages.record'), [
                $field('conversation') => $title === null || $title === '' ? $field('untitled') : $title,
                $field('body') => (string) $entry->body,
                $field('created_at') => $this->values->when($entry->created_at),
            ]);
        }

        $preference = DB::table('messaging_preferences')->where('user_id', $userId)->value('who_can_write');
        if (is_string($preference)) {
            $data['who_can_write'] = $preference;
            $records[] = new PersonalDataRecordDTO(__('personal_data.sources.private_messages.preference_record'), [
                $field('who_can_write') => __('personal_data.sources.private_messages.who_can_write.'.$preference),
            ]);
        }

        // Who the person blocked, by the public name the settings page shows them by
        $blocks = DB::table('messaging_blocks')->where('blocker_user_id', $userId)->orderBy('created_at')->get(['blocked_user_id', 'created_at']);
        /** @var array<string, string|null> $names */
        $names = $blocks->isEmpty() ? [] : UserModel::query()->withTrashed()
            ->whereIn('id', $blocks->pluck('blocked_user_id')->all())
            ->whereNull('anonymized_at')
            ->pluck('display_name', 'id')
            ->all();

        foreach ($blocks as $block) {
            $name = $names[(string) $block->blocked_user_id] ?? null;
            $blockedAt = is_string($block->created_at) ? CarbonImmutable::parse($block->created_at) : null;
            $data['blocks'][] = ['public_name' => $name, 'created_at' => $this->values->iso($blockedAt)];
            $records[] = new PersonalDataRecordDTO(__('personal_data.sources.private_messages.block_record'), [
                $field('person') => $this->values->text($name),
                $field('blocked_at') => $this->values->when($blockedAt),
            ]);
        }

        // The person's own reports: why and their note, never the copy, which holds others' words,
        // nor what the moderation decided, which whoever reported is not told
        $reports = DB::table('messaging_reports')->where('reporter_id', $userId)->orderBy('created_at')->get(['reason', 'note', 'created_at']);

        foreach ($reports as $report) {
            $reportedAt = is_string($report->created_at) ? CarbonImmutable::parse($report->created_at) : null;
            $data['reports'][] = [
                'reason' => $report->reason,
                'note' => $report->note,
                'created_at' => $this->values->iso($reportedAt),
            ];
            $records[] = new PersonalDataRecordDTO(__('personal_data.sources.private_messages.report_record'), [
                $field('reason') => __('messaging.reports.reasons.'.$report->reason),
                $field('note') => $this->values->text(is_string($report->note) ? $report->note : null),
                $field('reported_at') => $this->values->when($reportedAt),
            ]);
        }

        // Never their text, which is gone, nor who decided it or reported them
        $hidden = MessagingEntryModel::query()
            ->where('author_user_id', $userId)
            ->whereNotNull('hidden_at')
            ->whereNotNull('hidden_reason')
            ->orderBy('hidden_at')
            ->orderBy('number')
            ->get();

        foreach ($hidden as $entry) {
            $data['hidden_messages'][] = [
                'conversation_id' => $entry->conversation_id,
                'number' => $entry->number,
                'created_at' => $this->values->iso($entry->created_at),
                'hidden_at' => $this->values->iso($entry->hidden_at),
                'reason' => $entry->hidden_reason,
            ];
            $records[] = new PersonalDataRecordDTO(__('personal_data.sources.private_messages.hidden_record'), [
                $field('created_at') => $this->values->when($entry->created_at),
                $field('hidden_at') => $this->values->when($entry->hidden_at),
                $field('reason') => (string) $entry->hidden_reason,
            ]);
        }

        foreach (MessagingRestrictionModel::query()->where('user_id', $userId)->orderBy('created_at')->get() as $withdrawal) {
            $reason = $withdrawal->for_person ? $withdrawal->reason : null;
            $data['withdrawals'][] = [
                'created_at' => $this->values->iso($withdrawal->created_at),
                'until' => $this->values->iso($withdrawal->until),
                'ended_at' => $this->values->iso($withdrawal->ended_at),
                'reason' => $reason,
                'has_reason_not_told' => $reason === null && $withdrawal->reason !== null,
            ];
            $records[] = new PersonalDataRecordDTO(__('personal_data.sources.private_messages.withdrawal_record'), [
                $field('withdrawn_at') => $this->values->when($withdrawal->created_at),
                $field('until') => $this->values->when($withdrawal->until),
                ...($withdrawal->ended_at === null ? [] : [$field('given_back_at') => $this->values->when($withdrawal->ended_at)]),
                $field('reason') => $reason === null && $withdrawal->reason !== null ? $field('reason_not_told') : $this->values->text($reason),
            ]);
        }

        return $records === [] ? PersonalDataExportDTO::nothing() : new PersonalDataExportDTO($data, $records);
    }

    protected function eraseForAccount(string $userId): PersonalDataErasureDTO
    {
        $this->messaging->forget($userId);

        return PersonalDataErasureDTO::erased();
    }
}
