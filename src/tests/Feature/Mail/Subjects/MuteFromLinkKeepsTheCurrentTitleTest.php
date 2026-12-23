<?php

declare(strict_types=1);

namespace Tests\Feature\Mail\Subjects;

use App\Application\Activity\Services\ActivitySourceRegistryInterface;
use App\Application\Mail\DTOs\MailSubjectDTO;
use App\Application\Mail\Services\MailSubjectMuteServiceInterface;
use App\Application\Mail\Services\MailUnsubscribeLinksInterface;
use App\Domain\Mail\ValueObjects\MutedMailSubject;
use App\Domain\Proposals\Enums\ProposalStatus;
use App\Infrastructure\Persistence\Eloquent\Models\ArticleModel;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingConversationModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingParticipantModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Activity\DescribingActivitySource;
use Tests\Support\Authorization\CreatesUsersWithPermissions;
use Tests\TestCase;

/**
 * The link of an old mail carries the title a thing had then, which may name somebody whose data
 * was erased since (core#1206): muting from it stores the title of now, or none, never that text.
 */
final class MuteFromLinkKeepsTheCurrentTitleTest extends TestCase
{
    use CreatesUsersWithPermissions;
    use LazilyRefreshDatabase;

    private const string OLD_TITLE = 'Homenaje a Marta Ruiz';

    private UserModel $user;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('es');
        $this->user = UserModel::factory()->create();
    }

    public function test_an_event_is_stored_with_its_title_of_now(): void
    {
        $event = EventModel::factory()->create(['title' => 'Homenaje', 'is_published' => true]);

        $this->assertSame('Homenaje', $this->muteFromLink('core.event', $event->id)->label);
    }

    public function test_an_event_that_is_no_longer_published_is_stored_without_title(): void
    {
        $event = EventModel::factory()->create(['title' => 'Homenaje', 'is_published' => false]);

        $this->assertNull($this->muteFromLink('core.event', $event->id)->label);
    }

    public function test_a_proposal_is_named_to_whoever_made_it(): void
    {
        $article = ArticleModel::factory()->create(['title' => 'Crónica', 'is_published' => false, 'proposed_by' => $this->user->id, 'proposal_status' => ProposalStatus::Rejected]);

        $this->assertSame('Crónica', $this->muteFromLink('core.proposal', $article->id)->label);
    }

    public function test_a_proposal_is_named_to_whoever_reviews_its_type_and_nobody_else(): void
    {
        $event = EventModel::factory()->create(['title' => 'Jornada', 'is_published' => false, 'proposed_by' => UserModel::factory()->create()->id, 'proposal_status' => ProposalStatus::PendingReview, 'submitted_at' => now()]);

        $this->assertNull($this->muteFromLink('core.proposal', $event->id)->label);
        $this->user = $this->editorWithPermissions(['articles.review']);
        $this->assertNull($this->muteFromLink('core.proposal', $event->id)->label);
        $this->user = $this->editorWithPermissions(['events.review']);
        $this->assertSame('Jornada', $this->muteFromLink('core.proposal', $event->id)->label);
    }

    public function test_a_conversation_is_named_only_to_whoever_reads_it(): void
    {
        $id = Str::uuid7()->toString();
        MessagingConversationModel::query()->create(['id' => $id, 'kind' => 'free', 'title' => 'Partida del sábado', 'status' => 'open', 'last_activity_at' => now()]);

        $this->assertNull($this->muteFromLink('core.conversation', $id)->label);

        MessagingParticipantModel::query()->create(['conversation_id' => $id, 'kind' => 'account', 'user_id' => $this->user->id, 'joined_at' => now()]);
        $this->assertSame('Partida del sábado', $this->muteFromLink('core.conversation', $id)->label);
    }

    public function test_a_module_names_its_thing_through_its_activity_source(): void
    {
        $id = Str::uuid7()->toString();
        $asked = [];
        $this->moduleDescribes(function (array $ids, ?object $viewer) use (&$asked): array {
            $asked[] = [$ids, $viewer instanceof UserModel ? $viewer->id : null];

            return DescribingActivitySource::titled($ids[0], 'Los ecos');
        });

        $this->assertSame('Los ecos', $this->muteFromLink('example-module.thing', $id)->label);
        // Asked for the account of the link, whoever is signed in
        $this->assertSame([[[$id], $this->user->id]], $asked);
    }

    public function test_what_the_module_does_not_show_the_person_is_stored_without_title(): void
    {
        $this->moduleDescribes(static fn (): array => []);

        $this->assertNull($this->muteFromLink('example-module.thing', Str::uuid7()->toString())->label);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function thingsNobodyNames(): array
    {
        return [
            'a type without a source' => ['surveys.survey', '019a0000-0000-7000-8000-000000000001'],
            'an event that is gone' => ['core.event', '019a0000-0000-7000-8000-000000000001'],
            'an id that is not a uuid' => ['core.event', 'c-1'],
            'a proposal with such an id' => ['core.proposal', 'c-1'],
            'a conversation with such an id' => ['core.conversation', 'c-1'],
        ];
    }

    #[DataProvider('thingsNobodyNames')]
    public function test_it_is_muted_without_title_when_nobody_can_name_it(string $type, string $id): void
    {
        $muted = $this->muteFromLink($type, $id);

        $this->assertNull($muted->label);
        $this->assertSame('example-subjects.campaign', $muted->typeLabel);
    }

    public function test_muting_again_replaces_a_stored_title_that_is_no_longer_true(): void
    {
        $event = EventModel::factory()->create(['title' => 'Homenaje', 'is_published' => true]);
        $this->mutes()->mute($this->user, new MailSubjectDTO('core.event', $event->id, self::OLD_TITLE));
        $this->assertSame('Homenaje', $this->muteFromLink('core.event', $event->id)->label);

        $this->mutes()->mute($this->user, new MailSubjectDTO('surveys.survey', 's-1', self::OLD_TITLE));
        $this->assertNull($this->muteFromLink('surveys.survey', 's-1')->label);
    }

    public function test_a_title_that_cannot_be_read_does_not_stop_the_mute_and_logs_only_the_failure(): void
    {
        $log = Log::spy();
        $this->moduleDescribes(static fn (): array => throw new RuntimeException('Marta Ruiz <marta@example.test>'));

        $this->assertNull($this->muteFromLink('example-module.thing', 'c-1')->label);
        $this->assertNothingPersonalLogged($log);
    }

    public function test_a_failing_check_does_not_stop_the_mute_and_logs_only_the_class(): void
    {
        $log = Log::spy();
        $event = EventModel::factory()->create(['title' => 'Homenaje', 'is_published' => true]);
        EventModel::retrieved(static fn () => throw new RuntimeException(self::OLD_TITLE));

        try {
            $this->assertNull($this->muteFromLink('core.event', $event->id)->label);
        } finally {
            EventModel::flushEventListeners();
        }

        $log->shouldHaveReceived('warning')->once()->withArgs(static fn (string $message, array $context): bool => $context === ['type' => 'core.event', 'exception' => RuntimeException::class]);
        $this->assertNothingPersonalLogged($log);
    }

    /**
     * The thing is erased (and its mutes forgotten) between reading its title and storing it.
     */
    public function test_a_mute_forgotten_meanwhile_does_not_come_back_with_the_old_title(): void
    {
        $this->moduleDescribes(function (array $ids): array {
            $this->mutes()->forgetSubject('example-module.thing', $ids[0]);

            return DescribingActivitySource::titled($ids[0], self::OLD_TITLE);
        });

        $this->post($this->link('example-module.thing', 'c-1'))->assertRedirect();

        $this->assertDatabaseMissing('user_mail_subject_mutes', ['subject_id' => 'c-1']);
    }

    /**
     * @param  Closure(list<string>, ?object): array<string, mixed>  $describe
     */
    private function moduleDescribes(Closure $describe): void
    {
        $this->app->bind(DescribingActivitySource::class, static fn (): DescribingActivitySource => new DescribingActivitySource($describe));
        $this->app->make(ActivitySourceRegistryInterface::class)->register(DescribingActivitySource::class, 'example-module');
    }

    private function muteFromLink(string $type, string $id): MutedMailSubject
    {
        $this->post($this->link($type, $id))->assertRedirect();
        $this->assertDatabaseMissing('user_mail_subject_mutes', ['label' => self::OLD_TITLE]);

        $found = array_values(array_filter($this->mutes()->mutedFor($this->user), static fn (MutedMailSubject $muted): bool => $muted->type === $type && $muted->id === $id));
        $this->assertCount(1, $found);

        return $found[0];
    }

    private function link(string $type, string $id): string
    {
        return $this->app->make(MailUnsubscribeLinksInterface::class)
            ->muteSubjectUrl($this->user->id, new MailSubjectDTO($type, $id, self::OLD_TITLE, 'example-subjects.campaign'));
    }

    private function mutes(): MailSubjectMuteServiceInterface
    {
        return $this->app->make(MailSubjectMuteServiceInterface::class);
    }

    private function assertNothingPersonalLogged(MockInterface $log): void
    {
        foreach (['error', 'warning', 'info', 'log'] as $level) {
            $log->shouldNotHaveReceived($level, static fn (mixed ...$logged): bool => str_contains(print_r($logged, true), 'Marta') || str_contains(print_r($logged, true), 'marta@'));
        }
    }
}
