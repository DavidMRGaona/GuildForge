<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Sources;

use App\Application\PersonalData\Contracts\ExportsPersonalDataInBatches;
use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Application\PersonalData\PersonalDataBatches;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\EmailLogModel;
use App\Infrastructure\PersonalData\Batches\RowsInBatches;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The log of mails sent (core#1140), which only knows addresses: an account is found by its verified
 * one. Erasing keeps the status and the dates, which the quota and the statistics count. What went to
 * an address the account had before stays until the log's own period ends.
 */
final readonly class EmailLogPersonalDataSource implements ExportsPersonalDataInBatches, PersonalDataSourceInterface
{
    public function __construct(private PersonalDataValues $values) {}

    public function key(): string
    {
        return 'core.email-log';
    }

    public function label(): string
    {
        return __('personal_data.sources.email_log.label');
    }

    public function describe(): array
    {
        return [new PersonalDataCategoryDTO(
            __('personal_data.sources.email_log.categories.mails'),
            __('personal_data.sources.email_log.categories.mails_purpose'),
            PersonalDataLegalBasis::LegitimateInterests,
        )];
    }

    public function exportFor(PersonalDataSubject $subject): PersonalDataExportDTO
    {
        return PersonalDataBatches::collect($this->exportInBatches($subject));
    }

    public function exportInBatches(PersonalDataSubject $subject): iterable
    {
        $email = $subject->email();

        if ($email === null) {
            return;
        }

        $field = static fn (string $name): string => __('personal_data.sources.email_log.fields.'.$name);

        foreach (RowsInBatches::of($this->rowsWith('recipient', $email), 'created_at') as $logs) {
            $mails = [];
            $records = [];

            foreach ($logs as $log) {
                $when = $log->sent_at ?? $log->created_at;
                $mails[] = ['sent_at' => $this->values->iso($when), 'subject' => $log->subject, 'status' => $log->status->value];
                $records[] = new PersonalDataRecordDTO(__('personal_data.sources.email_log.record'), [
                    $field('sent_at') => $this->values->when($when),
                    $field('subject') => $this->values->text($log->subject),
                    $field('status') => $log->status->label(),
                ]);
            }

            yield new PersonalDataExportDTO(['mails' => $mails], $records);
        }
    }

    /**
     * The provider's identifier goes too: with it, its own log names the person. Without it a late
     * notice finds no row. Whoever got the same mail loses theirs as well, or being the only one left
     * under it, they would be marked with what the provider tells about the person erased.
     */
    public function eraseFor(PersonalDataSubject $subject): PersonalDataErasureDTO
    {
        $email = $subject->email();

        if ($email === null) {
            return PersonalDataErasureDTO::erased();
        }

        DB::transaction(function () use ($email): void {
            EmailLogModel::query()
                ->whereIn('message_id', $this->rowsWith('recipient', $email)->whereNotNull('message_id')->select('message_id'))
                ->update(['message_id' => null]);

            $this->rowsWith('recipient', $email)->update([
                'recipient' => '',
                'subject' => null,
                'error_message' => null,
                'message_id' => null,
                'metadata' => null,
            ]);

            // The site may send from the address of whoever runs it
            $this->rowsWith('sender', $email)->update(['sender' => null]);
        });

        return PersonalDataErasureDTO::anonymized();
    }

    /**
     * @param  'recipient'|'sender'  $column
     * @return Builder<EmailLogModel>
     */
    private function rowsWith(string $column, #[\SensitiveParameter] string $email): Builder
    {
        return EmailLogModel::query()->whereRaw("LOWER(TRIM({$column})) = ?", [$email]);
    }
}
