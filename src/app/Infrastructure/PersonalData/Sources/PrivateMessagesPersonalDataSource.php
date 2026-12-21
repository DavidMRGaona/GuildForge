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
use Illuminate\Support\Facades\DB;

/**
 * Private messages the person wrote (core#1055, core#902), never what others wrote to them: those
 * are the other people's data. Erasing is MessagingErasureInterface::forget(): the text goes, the
 * account leaves every conversation, its blocks, reports and limits go.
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
        return [new PersonalDataCategoryDTO(
            __('personal_data.sources.private_messages.categories.messages'),
            __('personal_data.sources.private_messages.categories.messages_purpose'),
            PersonalDataLegalBasis::Contract,
        )];
    }

    protected function exportForAccount(string $userId): PersonalDataExportDTO
    {
        $entries = MessagingEntryModel::query()
            ->where('author_user_id', $userId)
            ->where('kind', EntryKind::Message->value)
            ->whereNotNull('body')
            ->orderBy('created_at')
            ->orderBy('number')
            ->get();

        if ($entries->isEmpty()) {
            return PersonalDataExportDTO::nothing();
        }

        /** @var array<string, string|null> $titles */
        $titles = DB::table('messaging_conversations')
            ->whereIn('id', $entries->pluck('conversation_id')->unique()->values()->all())
            ->pluck('title', 'id')
            ->all();
        $field = static fn (string $name): string => __('personal_data.sources.private_messages.fields.'.$name);
        $data = ['messages' => []];
        $records = [];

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

        return new PersonalDataExportDTO($data, $records);
    }

    protected function eraseForAccount(string $userId): PersonalDataErasureDTO
    {
        $this->messaging->forget($userId);

        return PersonalDataErasureDTO::erased();
    }
}
