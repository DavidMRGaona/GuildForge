<?php

declare(strict_types=1);

namespace Tests\Feature\Mail\Subjects;

use App\Application\Activity\Services\ActivitySourceRegistryInterface;
use App\Application\Mail\DTOs\MailSubjectDTO;
use App\Application\Mail\Services\MailSubjectMuteServiceInterface;
use App\Application\PersonalData\Services\PersonalDataReaderInterface;
use App\Application\PersonalData\Services\PersonalDataSourceRegistryInterface;
use App\Domain\Mail\ValueObjects\MutedMailSubject;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Domain\Proposals\Enums\ProposalStatus;
use App\Infrastructure\Messaging\Services\ConversationMailSubject;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingConversationModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingParticipantModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\Support\Activity\DescribingActivitySource;
use Tests\Support\PersonalData\FakePersonalDataSource;
use Tests\TestCase;

/**
 * A title stored when something was muted may name somebody whose data was erased since (core#1228,
 * core#1171), and no text can be told to name nobody: what can be read is read when it is shown,
 * and the rest is emptied for everybody by any erasure.
 */
final class MutedTitlesStayCurrentTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string OLD_TITLE = 'Homenaje a Marta Ruiz';

    private UserModel $user;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('es');
        $this->user = UserModel::factory()->create(['display_name' => 'Ana']);
    }

    public function test_the_list_shows_the_title_the_thing_has_now(): void
    {
        $event = EventModel::factory()->create(['title' => self::OLD_TITLE, 'is_published' => true]);
        $this->mutes()->mute($this->user, new MailSubjectDTO('core.event', $event->id, self::OLD_TITLE));
        $event->update(['title' => 'Homenaje']);

        $this->assertSame(['Homenaje'], $this->titles());
    }

    public function test_a_title_that_can_be_read_is_not_stored(): void
    {
        $event = EventModel::factory()->create(['title' => self::OLD_TITLE, 'is_published' => true]);
        $this->moduleDescribes(static fn (array $ids): array => DescribingActivitySource::titled($ids[0], 'Los ecos'));

        $this->mutes()->mute($this->user, new MailSubjectDTO('core.event', $event->id, self::OLD_TITLE));
        $this->mutes()->mute($this->user, new MailSubjectDTO('example-module.thing', 'c-1', self::OLD_TITLE));

        $this->assertSame([null, null], $this->storedTitles());
    }

    public function test_a_title_stored_before_is_never_shown_when_it_can_be_read(): void
    {
        $event = EventModel::factory()->create(['title' => 'Homenaje', 'is_published' => true]);
        $this->store('core.event', $event->id);
        $this->assertSame(['Homenaje'], $this->titles());

        // Nor when the person may no longer read it
        $event->update(['is_published' => false]);
        $this->assertSame([null], $this->titles());
    }

    public function test_a_title_nothing_in_the_core_can_read_is_kept(): void
    {
        $this->mutes()->mute($this->user, new MailSubjectDTO('surveys.survey', 's-1', 'Cena de Navidad'));

        $this->assertSame(['Cena de Navidad'], $this->titles());
    }

    public function test_a_source_that_fails_costs_its_titles_alone(): void
    {
        $log = Log::spy();
        $event = EventModel::factory()->create(['title' => 'Homenaje', 'is_published' => true]);
        $this->moduleDescribes(static fn (): array => throw new RuntimeException(self::OLD_TITLE));
        $this->store('core.event', $event->id);
        $this->travel(1)->minutes();
        $this->store('example-module.thing', 'c-1');

        $this->assertSame([null, 'Homenaje'], $this->titles());
        $log->shouldNotHaveReceived('warning', static fn (mixed ...$logged): bool => str_contains(print_r($logged, true), 'Marta'));
    }

    public function test_the_account_page_and_the_copy_survive_a_title_that_cannot_be_read(): void
    {
        $this->moduleDescribes(static fn (): array => throw new RuntimeException(self::OLD_TITLE));
        $this->store('example-module.thing', 'c-1');

        $this->actingAs($this->user)->get('/perfil?tab=mail')
            ->assertOk()
            ->assertInertia(static fn (Assert $page): Assert => $page->where('mailPreferences.mutedSubjects.0.label', null));

        $copy = $this->personalData()->exportFor(PersonalDataSubject::forAccount($this->user->id));
        $this->assertSame([], $copy->failedSources);
        $this->assertStringNotContainsString('Homenaje a Marta', print_r($copy->exports, true));
    }

    /**
     * Muting more things asks the database no more often, whatever their type.
     */
    public function test_things_of_one_type_are_read_together(): void
    {
        $this->storeOneOfEach();
        $few = $this->queriesToList();
        $this->storeOneOfEach();
        $this->storeOneOfEach();

        $this->assertCount(9, $this->titles());
        $this->assertSame($few, $this->queriesToList());
    }

    public function test_an_erasure_that_fails_empties_nothing(): void
    {
        $this->store('surveys.survey', 's-1');
        $this->app->bind('test.failing', static fn (): FakePersonalDataSource => new FakePersonalDataSource('core.zz-failing', erase: static fn () => throw new RuntimeException));
        $this->app->make(PersonalDataSourceRegistryInterface::class)->register('test.failing');

        $this->assertFalse($this->personalData()->eraseFor(PersonalDataSubject::forAccount(UserModel::factory()->create()->id))->isRead());

        $this->assertSame([self::OLD_TITLE], $this->storedTitles());
    }

    public function test_unmuting_names_the_thing_as_it_is_now(): void
    {
        $event = EventModel::factory()->create(['title' => 'Homenaje', 'is_published' => true]);
        $this->store('core.event', $event->id);

        $this->assertSame('Homenaje', $this->mutes()->unmute($this->user, 'core.event', $event->id)?->label);
    }

    public function test_erasing_anybody_empties_every_stored_title_and_keeps_the_mutes(): void
    {
        $this->store('surveys.survey', 's-1');
        $this->store('core.event', Str::uuid7()->toString());
        $marta = UserModel::factory()->create();
        $this->mutes()->mute($marta, new MailSubjectDTO('surveys.survey', 's-1', 'Cena'));

        $this->assertTrue($this->personalData()->eraseFor(PersonalDataSubject::forAccount($marta->id))->isRead());

        $this->assertSame([null, null], $this->storedTitles());
        $this->assertTrue($this->mutes()->isMuted($this->user, new MailSubjectDTO('surveys.survey', 's-1', 'Cena')));
    }

    /**
     * Somebody without an account (a guest) may be named in a title like anybody else.
     */
    public function test_erasing_an_address_without_account_empties_them_too(): void
    {
        $this->store('surveys.survey', 's-1');

        $this->assertTrue($this->personalData()->eraseFor(PersonalDataSubject::forEmail('marta@example.test'))->isRead());

        $this->assertSame([null], $this->storedTitles());
    }

    public function test_previewing_an_erasure_empties_nothing(): void
    {
        $this->store('surveys.survey', 's-1');

        $this->assertTrue($this->personalData()->previewErasure(PersonalDataSubject::forAccount(UserModel::factory()->create()->id))->isRead());

        $this->assertSame([self::OLD_TITLE], $this->storedTitles());
    }

    public function test_the_copy_of_the_data_holds_the_title_of_now(): void
    {
        $event = EventModel::factory()->create(['title' => 'Homenaje', 'is_published' => true]);
        $this->store('core.event', $event->id);

        $copy = $this->personalData()->exportFrom('core.mail-subject-mutes', PersonalDataSubject::forAccount($this->user->id));

        $exported = json_encode([$copy->export?->export->data, $copy->export?->export->records], JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('Homenaje', $exported);
        $this->assertStringNotContainsString('Marta', $exported);
    }

    public function test_an_untitled_conversation_stops_naming_whoever_erased_their_data(): void
    {
        $marta = UserModel::factory()->create(['display_name' => 'Marta Ruiz']);
        $id = $this->conversationWith($marta);
        $this->mutes()->mute($this->user, $this->app->make(ConversationMailSubject::class)->of($id));
        $this->assertSame(['Conversación con Ana, Marta Ruiz'], $this->titles());
        $this->assertSame([null], $this->storedTitles());

        $this->assertTrue($this->personalData()->eraseFor(PersonalDataSubject::forAccount($marta->id))->isRead());

        $this->assertStringNotContainsString('Marta', (string) $this->titles()[0]);
        $this->assertSame([null], $this->storedTitles());
    }

    /**
     * Rows stored before core#1171, with the names in them.
     */
    public function test_names_already_stored_of_a_conversation_are_not_shown_and_go_with_the_erasure(): void
    {
        $marta = UserModel::factory()->create(['display_name' => 'Marta']);
        $id = $this->conversationWith($marta);
        $this->store('core.conversation', $id);

        $this->assertSame(['Conversación con Ana, Marta'], $this->titles());
        $this->assertTrue($this->personalData()->previewErasure(PersonalDataSubject::forAccount($marta->id))->isRead());
        $this->assertSame([self::OLD_TITLE], $this->storedTitles());
        $this->assertTrue($this->personalData()->eraseFor(PersonalDataSubject::forAccount($marta->id))->isRead());
        $this->assertSame([null], $this->storedTitles());
    }

    private function storeOneOfEach(): void
    {
        $this->store('core.event', EventModel::factory()->create(['is_published' => true])->id);
        $this->store('core.proposal', EventModel::factory()->create(['is_published' => false, 'proposed_by' => $this->user->id, 'proposal_status' => ProposalStatus::Rejected])->id);
        $this->store('core.conversation', $this->conversationWith(UserModel::factory()->create()));
    }

    private function queriesToList(): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->titles();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    private function conversationWith(UserModel $other): string
    {
        $id = Str::uuid7()->toString();
        MessagingConversationModel::query()->create(['id' => $id, 'kind' => 'free', 'title' => null, 'status' => 'open', 'last_activity_at' => now()]);

        foreach ([$this->user, $other] as $person) {
            MessagingParticipantModel::query()->create(['conversation_id' => $id, 'kind' => 'account', 'user_id' => $person->id, 'joined_at' => now()]);
        }

        return $id;
    }

    /**
     * A row as it was stored before core#1228, title included.
     */
    private function store(string $type, string $id): void
    {
        DB::table('user_mail_subject_mutes')->insert([
            'id' => Str::uuid7()->toString(),
            'user_id' => $this->user->id,
            'subject_type' => $type,
            'subject_id' => $id,
            'label' => self::OLD_TITLE,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @param  Closure(list<string>, ?object): array<string, mixed>  $describe
     */
    private function moduleDescribes(Closure $describe): void
    {
        $this->app->bind(DescribingActivitySource::class, static fn (): DescribingActivitySource => new DescribingActivitySource($describe));
        $this->app->make(ActivitySourceRegistryInterface::class)->register(DescribingActivitySource::class, 'example-module');
    }

    /**
     * @return list<string|null>
     */
    private function titles(): array
    {
        return array_map(static fn (MutedMailSubject $muted): ?string => $muted->label, $this->mutes()->mutedFor($this->user));
    }

    /**
     * @return list<string|null>
     */
    private function storedTitles(): array
    {
        return array_values(DB::table('user_mail_subject_mutes')->where('user_id', $this->user->id)->pluck('label')->all());
    }

    private function mutes(): MailSubjectMuteServiceInterface
    {
        return $this->app->make(MailSubjectMuteServiceInterface::class);
    }

    private function personalData(): PersonalDataReaderInterface
    {
        return $this->app->make(PersonalDataReaderInterface::class);
    }
}
