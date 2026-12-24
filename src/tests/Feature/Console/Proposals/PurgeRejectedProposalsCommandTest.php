<?php

declare(strict_types=1);

namespace Tests\Feature\Console\Proposals;

use App\Application\Mail\Services\MailSubjectMuteServiceInterface;
use App\Application\Proposals\DTOs\ProposalSettingsDTO;
use App\Application\Proposals\DTOs\ProposalTypeSettingsDTO;
use App\Application\Proposals\Services\ProposalSettingsServiceInterface;
use App\Domain\Proposals\Enums\ProposalStatus;
use App\Infrastructure\Media\Jobs\ReleaseMediaFileJob;
use App\Infrastructure\Persistence\Eloquent\Models\ArticleModel;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class PurgeRejectedProposalsCommandTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_it_deletes_proposals_rejected_more_than_90_days_ago_by_default(): void
    {
        $old = EventModel::factory()->proposal(ProposalStatus::Rejected)->create(['reviewed_at' => now()->subDays(91)]);
        $recent = EventModel::factory()->proposal(ProposalStatus::Rejected)->create(['reviewed_at' => now()->subDays(89)]);

        $this->assertSame(['Rejected: 1', 'Of anonymized accounts: 0'], $this->purge());

        $this->assertNull(EventModel::query()->find($old->id));
        $this->assertNotNull(EventModel::query()->find($recent->id));
    }

    public function test_it_deletes_what_was_never_approved_of_anonymized_accounts(): void
    {
        // Neither the retention nor turning proposals off has a say
        $this->app->make(ProposalSettingsServiceInterface::class)->save(new ProposalSettingsDTO(
            events: new ProposalTypeSettingsDTO(enabled: false),
            articles: new ProposalTypeSettingsDTO(enabled: false),
            rejectedRetentionDays: ProposalSettingsDTO::MAX_RETENTION_DAYS,
        ));
        $anonymized = $this->account(['anonymized_at' => now()]);
        $both = $this->account(['anonymized_at' => now(), 'deleted_at' => now()]);
        $deactivated = $this->account(['deleted_at' => now()]);
        $active = $this->account([]);
        $gone = [];
        $kept = [];
        foreach ([$anonymized, $both, $deactivated, $active] as $account) {
            foreach (ProposalStatus::cases() as $status) {
                $isGone = in_array($account, [$anonymized, $both], true) && $status !== ProposalStatus::Approved;
                $event = EventModel::factory()->proposal($status, $account)->create()->id;
                $article = ArticleModel::factory()->proposal($status, $account)->create()->id;
                $isGone ? array_push($gone, $event, $article) : array_push($kept, $event, $article);
            }
        }
        $kept[] = EventModel::factory()->create()->id;

        $this->assertSame(['Rejected: 0', 'Of anonymized accounts: '.count($gone)], $this->purge());

        $this->assertEqualsCanonicalizing($kept, [...DB::table('events')->pluck('id'), ...DB::table('articles')->pluck('id')]);
        $this->assertSame(['Rejected: 0', 'Of anonymized accounts: 0'], $this->purge());
    }

    public function test_the_image_and_the_notices_of_a_deleted_proposal_go_with_it(): void
    {
        Queue::fake([ReleaseMediaFileJob::class]);
        $draft = EventModel::factory()
            ->proposal(ProposalStatus::Draft, $this->account(['anonymized_at' => now()]))
            ->create(['image_public_id' => 'events/2026/12/cartel']);
        $mutes = $this->createMock(MailSubjectMuteServiceInterface::class);
        $mutes->expects($this->once())->method('forgetSubject')->with('core.proposal', $draft->id);
        $this->app->instance(MailSubjectMuteServiceInterface::class, $mutes);

        $this->purge();

        Queue::assertPushed(ReleaseMediaFileJob::class, 1);
    }

    public function test_the_log_holds_numbers_only_and_nothing_when_there_was_nothing_to_delete(): void
    {
        $log = Log::spy();
        $this->purge();
        $log->shouldNotHaveReceived('info');
        EventModel::factory()->proposal(ProposalStatus::Draft, $this->account(['anonymized_at' => now()]))->create();

        $this->purge();

        $log->shouldHaveReceived('info')->once()->with('[Proposals] Unapproved proposals purged.', ['rejected' => 0, 'of_anonymized_accounts' => 1]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function account(array $attributes): UserModel
    {
        $account = UserModel::factory()->create();
        DB::table('users')->where('id', $account->id)->update(['updated_at' => now(), ...$attributes]);

        return $account;
    }

    /**
     * @return list<string>
     */
    private function purge(): array
    {
        $this->assertSame(0, Artisan::call('proposals:purge-rejected'));

        return array_values(array_filter(array_map(trim(...), explode("\n", Artisan::output()))));
    }
}
