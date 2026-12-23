<?php

declare(strict_types=1);

namespace App\Infrastructure\Activity\Jobs;

use App\Application\Activity\Services\ActivityPublisherInterface;
use App\Domain\Proposals\Enums\ProposalStatus;
use App\Domain\Proposals\Enums\ProposalType;
use App\Infrastructure\Activity\Sources\ProposalActivitySource;
use App\Infrastructure\Persistence\Eloquent\Models\ArticleModel;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Publishes the approved proposals of one account again (core#1188). They count only while the account has
 * a public name, so setting or clearing it changes what `core.proposal` reports for all of them at once.
 * Queued, and walked in batches by id: somebody may have proposed for years, and choosing a name should
 * not wait for it. The consumer reads each one again, so it does not matter what the name was meanwhile.
 */
final class PublishApprovedProposalsOfAccountJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function __construct(
        public readonly string $userId,
        public readonly int $chunk = 500,
    ) {}

    public function handle(ActivityPublisherInterface $activity): void
    {
        foreach (ProposalType::cases() as $type) {
            $proposals = match ($type) {
                ProposalType::Event => EventModel::query(),
                ProposalType::Article => ArticleModel::query(),
            };

            $proposals
                ->select('id')
                ->where('proposed_by', $this->userId)
                ->where('proposal_status', ProposalStatus::Approved->value)
                ->chunkById(max(1, $this->chunk), static function ($contents) use ($activity, $type): void {
                    foreach ($contents as $content) {
                        $activity->recorded(ProposalActivitySource::TYPE, ProposalActivitySource::subjectIdOf($type, (string) $content->getKey()));
                    }
                });
        }
    }
}
