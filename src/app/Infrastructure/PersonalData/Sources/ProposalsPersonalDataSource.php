<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Sources;

use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Application\Proposals\Services\ProposalServiceInterface;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use App\Domain\Proposals\Enums\ProposalStatus;
use App\Infrastructure\Persistence\Eloquent\Models\ArticleModel;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Events and articles the person proposed (core#1055, core#570), with their notes for the review.
 * Erasing deletes what was never published and takes the notes away from what was: the published
 * event or article stays, as the site's own content, so the answer is Anonymized.
 */
final class ProposalsPersonalDataSource extends AccountScopedPersonalDataSource
{
    private const array TYPES = ['event' => EventModel::class, 'article' => ArticleModel::class];

    public function __construct(
        private readonly ProposalServiceInterface $proposals,
        private readonly PersonalDataValues $values,
    ) {}

    public function key(): string
    {
        return 'core.proposals';
    }

    public function label(): string
    {
        return __('personal_data.sources.proposals.label');
    }

    public function describe(): array
    {
        return [new PersonalDataCategoryDTO(
            __('personal_data.sources.proposals.categories.proposals'),
            __('personal_data.sources.proposals.categories.proposals_purpose'),
            PersonalDataLegalBasis::Contract,
        )];
    }

    protected function exportForAccount(string $userId): PersonalDataExportDTO
    {
        $field = static fn (string $name): string => __('personal_data.sources.proposals.fields.'.$name);
        $data = ['proposals' => []];
        $records = [];

        foreach (self::TYPES as $type => $model) {
            foreach ($this->proposedBy($model, $userId)->orderBy('submitted_at')->get() as $proposal) {
                $stored = $proposal->getAttribute('proposal_status');
                $status = $stored instanceof ProposalStatus ? $stored->value : (string) $stored;
                $data['proposals'][] = [
                    'type' => $type,
                    'id' => (string) $proposal->getKey(),
                    'title' => (string) $proposal->getAttribute('title'),
                    'status' => $status,
                    'note' => $proposal->getAttribute('proposal_note'),
                    'submitted_at' => $this->values->iso($proposal->getAttribute('submitted_at')),
                    'reviewed_at' => $this->values->iso($proposal->getAttribute('reviewed_at')),
                ];
                $records[] = new PersonalDataRecordDTO(__('personal_data.sources.proposals.record'), [
                    $field('type') => __('personal_data.sources.proposals.types.'.$type),
                    $field('title') => (string) $proposal->getAttribute('title'),
                    $field('status') => $status === '' ? $this->values->text(null) : __('personal_data.sources.proposals.statuses.'.$status),
                    $field('note') => $this->values->text($proposal->getAttribute('proposal_note')),
                    $field('submitted_at') => $this->values->when($proposal->getAttribute('submitted_at')),
                    $field('reviewed_at') => $this->values->when($proposal->getAttribute('reviewed_at')),
                ]);
            }
        }

        return $records === [] ? PersonalDataExportDTO::nothing() : new PersonalDataExportDTO($data, $records);
    }

    protected function eraseForAccount(string $userId): PersonalDataErasureDTO
    {
        // What was never published goes, images and listeners included (core#570)
        $this->proposals->deleteUnpublishedOf($userId);

        foreach (self::TYPES as $model) {
            $this->proposedBy($model, $userId)->whereNotNull('proposal_note')->update(['proposal_note' => null]);
        }

        return PersonalDataErasureDTO::anonymized();
    }

    /**
     * Unsent drafts included: they are the person's too.
     *
     * @param  class-string<EventModel|ArticleModel>  $model
     * @return Builder<Model>
     */
    private function proposedBy(string $model, string $userId): Builder
    {
        /** @var Builder<Model> */
        return $model::query()->includingUnsubmittedProposals()->where('proposed_by', $userId);
    }
}
