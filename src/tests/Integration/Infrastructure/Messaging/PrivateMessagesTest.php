<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\Messaging;

use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\Messaging\DTOs\ConversationSummaryDTO;
use App\Application\Messaging\DTOs\EntryDTO;
use App\Application\Messaging\Services\ConversationAccessInterface;
use App\Application\Messaging\Services\ConversationReaderInterface;
use App\Application\Messaging\Services\MessagingPeopleInterface;
use App\Application\Messaging\Services\MessagingSettingsServiceInterface;
use App\Application\Messaging\Services\PrivateMessagesInterface;
use App\Application\Services\UserServiceInterface;
use App\Domain\Messaging\Enums\MessagingOpenTo;
use App\Domain\Messaging\Exceptions\ConversationNotFoundException;
use App\Domain\Messaging\Exceptions\ConversationRefusedException;
use App\Domain\Messaging\ValueObjects\ConversationId;
use App\Domain\Profiles\ProfileVisibility;
use App\Infrastructure\Messaging\Services\PrivateMessages;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingConversationModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingEntryModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserProfileModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * Free conversations between people (core#902): who reads, who writes, with whom, and what is left
 * after leaving or anonymizing.
 */
final class PrivateMessagesTest extends TestCase
{
    use LazilyRefreshDatabase;

    private PrivateMessagesInterface $messages;

    private ConversationReaderInterface $reader;

    protected function setUp(): void
    {
        parent::setUp();

        app(MessagingSettingsServiceInterface::class)->save(MessagingOpenTo::PublicNames);
        $this->messages = app(PrivateMessagesInterface::class);
        $this->reader = app(ConversationReaderInterface::class);
    }

    public function test_only_the_participants_read_a_conversation_not_even_the_administration(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $admin = UserModel::factory()->admin()->create(['display_name' => 'Admin']);

        $id = $this->messages->start($ana, 'Partida', [$this->handle($luis)], 'Hola');

        $access = app(ConversationAccessInterface::class);
        $this->assertTrue($access->canRead((string) $ana->id, $id));
        $this->assertTrue($access->canRead((string) $luis->id, $id));
        $this->assertFalse($access->canRead((string) $admin->id, $id));

        $this->expectException(ConversationNotFoundException::class);
        $this->reader->thread($admin, $id);
    }

    public function test_the_site_setting_decides_who_opens_conversations(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');

        app(MessagingSettingsServiceInterface::class)->save(MessagingOpenTo::Off);
        $this->assertRefused(ConversationRefusedException::OFF, fn () => $this->messages->start($ana, null, [$this->handle($luis)], 'Hola'));

        app(MessagingSettingsServiceInterface::class)->save(MessagingOpenTo::AssociationMembers);
        $this->assertRefused(ConversationRefusedException::MEMBERS_ONLY, fn () => $this->messages->start($ana, null, [$this->handle($luis)], 'Hola'));

        app(AuthorizationServiceInterface::class)->assignRole($ana, 'socio');
        $this->assertRefused(ConversationRefusedException::UNAVAILABLE_PEOPLE, fn () => $this->messages->start($ana, null, [$this->handle($luis)], 'Hola'));

        app(AuthorizationServiceInterface::class)->assignRole($luis, 'socio');
        $this->messages->start($ana, null, [$this->handle($luis)], 'Hola');
        $this->assertSame(1, MessagingConversationModel::query()->count());
    }

    public function test_writing_in_an_existing_conversation_does_not_depend_on_the_setting(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $id = $this->messages->start($ana, null, [$this->handle($luis)], 'Hola');

        app(MessagingSettingsServiceInterface::class)->save(MessagingOpenTo::Off);

        $this->assertSame(2, $this->messages->post($luis, $id, 'Buenas')->number);
    }

    public function test_only_people_whose_profile_the_writer_sees_receive_conversations(): void
    {
        $ana = $this->person('Ana');
        $hidden = $this->person('Oculta', ProfileVisibility::Hidden);
        $association = $this->person('Socios', ProfileVisibility::Association);
        $noProfile = $this->person('Sin perfil');
        $noProfileHandle = $this->handle($noProfile);
        UserProfileModel::query()->whereKey($noProfile->id)->delete();
        $noName = $this->person('Sin nombre');
        $noName->forceFill(['display_name' => null])->save();
        $deactivated = $this->person('Desactivada');
        $deactivated->delete();
        $anonymized = $this->person('Anonimizada');
        $anonymizedHandle = $this->handle($anonymized);
        app(UserServiceInterface::class)->anonymize((string) $anonymized->id);

        foreach ([$this->handle($hidden), $this->handle($association), $noProfileHandle, $this->handle($noName), $this->handle($deactivated), $anonymizedHandle, 'nadie-con-esto'] as $handle) {
            $this->assertRefused(ConversationRefusedException::UNAVAILABLE_PEOPLE, fn () => $this->messages->start($ana, null, [$handle], 'Hola'));
        }

        $this->assertSame(0, MessagingConversationModel::query()->count());
    }

    #[TestWith(['  '])]
    #[TestWith(["\u{00A0}"])]
    public function test_whoever_writes_needs_a_public_name(string $blank): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $id = $this->messages->start($luis, null, [$this->handle($ana)], 'Hola');
        $ana->forceFill(['display_name' => $blank])->save();

        $this->assertRefused(ConversationRefusedException::NO_PUBLIC_NAME, fn () => $this->messages->start($ana, null, [$this->handle($luis)], 'Hola'));
        $this->assertRefused(ConversationRefusedException::NO_PUBLIC_NAME, fn () => $this->messages->post($ana, $id, 'Hola'));
        $this->assertSame(__('messaging.people.unnamed'), $this->reader->thread($luis, $id)->others[0]->name);
    }

    public function test_nobody_starts_a_conversation_with_somebody_named_with_no_break_spaces(): void
    {
        $ana = $this->person('Ana');
        $blank = $this->person('Luis');
        $blank->forceFill(['display_name' => "\u{00A0}"])->save();

        $this->assertRefused(ConversationRefusedException::UNAVAILABLE_PEOPLE, fn () => $this->messages->start($ana, null, [$this->handle($blank)], 'Hola'));
    }

    public function test_a_conversation_has_from_two_to_ten_people(): void
    {
        $ana = $this->person('Ana');
        $this->assertRefused(ConversationRefusedException::PARTICIPANTS, fn () => $this->messages->start($ana, null, [], 'Hola'));

        $handles = array_map(fn (int $i): string => $this->handle($this->person('Persona '.$i)), range(1, 10));
        $this->assertRefused(ConversationRefusedException::PARTICIPANTS, fn () => $this->messages->start($ana, null, $handles, 'Hola'));

        $id = $this->messages->start($ana, null, array_slice($handles, 0, 9), 'Hola');
        $this->assertCount(9, $this->reader->thread($ana, $id)->others);
    }

    public function test_five_new_conversations_a_day_and_replying_or_leaving_gives_none_back(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');

        $first = $this->messages->start($ana, null, [$this->handle($luis)], 'Uno');
        $this->messages->post($ana, $first, 'Respuesta');
        $this->messages->leave($ana, $first);
        foreach (range(2, 5) as $n) {
            $this->messages->start($ana, null, [$this->handle($luis)], (string) $n);
        }

        $this->assertSame(0, $this->messages->startsLeft($ana));
        $this->assertRefused(ConversationRefusedException::DAILY_LIMIT, fn () => $this->messages->start($ana, null, [$this->handle($luis)], 'Sexta'));

        Carbon::setTestNow(Carbon::now()->addHours(24)->addMinute());
        $this->assertSame(5, $this->messages->startsLeft($ana));
        Carbon::setTestNow();
    }

    public function test_entries_are_numbered_in_the_order_they_were_written_even_within_one_second(): void
    {
        Carbon::setTestNow('2026-12-14 10:00:00');
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $id = $this->messages->start($ana, null, [$this->handle($luis)], 'Uno');
        $this->messages->post($luis, $id, 'Dos');
        $this->messages->post($ana, $id, 'Tres');
        Carbon::setTestNow();

        $entries = $this->reader->thread($ana, $id)->entries;
        $this->assertSame([1, 2, 3], array_map(static fn (EntryDTO $entry): int => $entry->number, $entries));
        $this->assertSame([[['text' => 'Dos', 'href' => null]]], $entries[1]->lines);
        $this->assertFalse($entries[1]->mine);
        $this->assertTrue($entries[2]->mine);
    }

    public function test_unread_counts_messages_of_others_past_the_read_mark(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $id = $this->messages->start($ana, null, [$this->handle($luis)], 'Hola');

        $this->assertSame(0, $this->reader->unreadCount($ana));
        $this->assertSame(1, $this->reader->unreadCount($luis));

        // Opening it reads it, and replying then reads up to one's own message
        $this->messages->markRead($luis, $id, 1);
        $this->messages->post($luis, $id, 'Buenas');
        $this->assertSame(0, $this->reader->unreadCount($luis));
        $this->assertSame(1, $this->reader->unreadCount($ana));

        $this->messages->markRead($ana, $id, 2);
        $this->assertSame(0, $this->reader->unreadCount($ana));
    }

    public function test_replying_without_having_seen_the_others_messages_leaves_them_unread(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $id = $this->messages->start($ana, null, [$this->handle($luis)], 'Hola');
        $this->messages->markRead($luis, $id, 1);
        // Ana writes twice while Luis still shows the first message only
        $this->messages->post($ana, $id, 'Dos');
        $this->messages->post($ana, $id, 'Tres');

        $this->messages->post($luis, $id, 'Respuesta');

        $this->assertSame(1, $this->readThrough($id, $luis));
        $this->assertSame(1, $this->reader->unreadCount($luis));

        // Once caught up, replying reads up to one's own message
        $this->messages->markRead($luis, $id, 4);
        $this->messages->post($luis, $id, 'Otra');
        $this->assertSame(5, $this->readThrough($id, $luis));
    }

    public function test_leaving_twice_leaves_a_single_note(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $eva = $this->person('Eva');
        $id = $this->messages->start($ana, null, [$this->handle($luis), $this->handle($eva)], 'Hola');

        app(PrivateMessages::class)->leaveAs((string) $eva->id, $id);
        app(PrivateMessages::class)->leaveAs((string) $eva->id, $id);

        $this->assertSame(1, MessagingEntryModel::query()->where('conversation_id', $id->value)->where('kind', 'left')->count());
        $this->assertSame(2, MessagingConversationModel::query()->whereKey($id->value)->value('last_number'));
    }

    public function test_marking_read_never_goes_back_nor_past_the_end(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $id = $this->messages->start($ana, null, [$this->handle($luis)], 'Hola');
        $this->messages->post($ana, $id, 'Otra');

        $this->messages->markRead($luis, $id, 99);
        $this->assertSame(2, $this->readThrough($id, $luis));

        $this->messages->markRead($luis, $id, 1);
        $this->assertSame(2, $this->readThrough($id, $luis));
    }

    public function test_anyone_inside_adds_people_who_read_it_from_the_start_with_nothing_unread(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $eva = $this->person('Eva');
        $id = $this->messages->start($ana, 'Grupo', [$this->handle($luis)], 'Hola');

        $this->messages->addPeople($luis, $id, [$this->handle($eva)]);

        $thread = $this->reader->thread($eva, $id);
        $this->assertSame(['message', 'added'], array_map(static fn (EntryDTO $entry): string => $entry->kind, $thread->entries));
        $this->assertSame('Eva', $thread->entries[1]->subject?->name);
        $this->assertSame(0, $this->reader->unreadCount($eva));

        $this->assertRefused(ConversationRefusedException::ALREADY_IN, fn () => $this->messages->addPeople($ana, $id, [$this->handle($eva)]));
    }

    public function test_filling_again_a_conversation_one_was_left_alone_in_takes_one_of_the_days_starts(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $id = $this->messages->start($ana, null, [$this->handle($luis)], 'Hola');
        $this->messages->leave($luis, $id);
        $this->assertSame(4, $this->messages->startsLeft($ana));

        $this->messages->addPeople($ana, $id, [$this->handle($this->person('Eva'))]);
        $this->assertSame(3, $this->messages->startsLeft($ana));

        // While somebody else is in it, adding takes none
        $this->messages->addPeople($ana, $id, [$this->handle($this->person('Mar'))]);
        $this->assertSame(3, $this->messages->startsLeft($ana));

        DB::table('messaging_starts')->insert(array_map(static fn (int $i): array => ['id' => (string) Str::uuid7(), 'user_id' => $ana->id, 'created_at' => now()], range(1, 3)));
        foreach (['Eva', 'Mar'] as $name) {
            $this->messages->leave(UserModel::query()->where('display_name', $name)->firstOrFail(), $id);
        }
        $this->assertRefused(ConversationRefusedException::DAILY_LIMIT, fn () => $this->messages->addPeople($ana, $id, [$this->handle($this->person('Sol'))]));
    }

    public function test_a_conversation_takes_ten_people_at_most(): void
    {
        $ana = $this->person('Ana');
        $handles = array_map(fn (int $i): string => $this->handle($this->person('Persona '.$i)), range(1, 10));
        $id = $this->messages->start($ana, null, array_slice($handles, 0, 9), 'Hola');

        $this->assertRefused(ConversationRefusedException::FULL, fn () => $this->messages->addPeople($ana, $id, [$handles[9]]));
    }

    public function test_whoever_leaves_reads_nothing_more_and_the_last_one_out_takes_it_away(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $id = $this->messages->start($ana, null, [$this->handle($luis)], 'Hola');

        $this->messages->leave($ana, $id);

        $this->assertFalse(app(ConversationAccessInterface::class)->canRead((string) $ana->id, $id));
        $thread = $this->reader->thread($luis, $id);
        $this->assertSame('left', $thread->entries[1]->kind);
        $this->assertSame(ConversationRefusedException::ALONE, $thread->write->refusal);

        $this->messages->leave($luis, $id);
        $this->assertSame(0, MessagingConversationModel::query()->count());
        $this->assertSame(0, MessagingEntryModel::query()->count());
    }

    public function test_only_ones_own_message_is_deleted_and_it_stays_as_deleted(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $id = $this->messages->start($ana, null, [$this->handle($luis)], 'Hola');
        $entryId = MessagingEntryModel::query()->where('conversation_id', $id->value)->value('id');

        $this->assertRefused(ConversationRefusedException::NOT_OWN, fn () => $this->messages->deleteMessage($luis, (string) $entryId));

        $deleted = $this->messages->deleteMessage($ana, (string) $entryId);
        $this->assertSame(EntryDTO::DELETED, $deleted->state);
        $this->assertSame([], $deleted->lines);
        $this->assertNull(MessagingEntryModel::query()->whereKey($entryId)->value('body'));
        $this->assertRefused(ConversationRefusedException::NOT_OWN, fn () => $this->messages->deleteMessage($ana, (string) $entryId));
    }

    public function test_the_inbox_lists_ones_conversations_latest_first_with_a_line_of_the_last_message(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $eva = $this->person('Eva');
        $older = $this->messages->start($ana, null, [$this->handle($luis)], 'Antigua');
        Carbon::setTestNow(Carbon::now()->addMinute());
        $newer = $this->messages->start($eva, 'Rol', [$this->handle($ana)], "Primera línea\nsegunda");
        Carbon::setTestNow();

        $page = $this->reader->inbox($ana, 1, false);
        $this->assertSame(2, $page->total);
        $this->assertSame([$newer->value, $older->value], array_map(static fn (ConversationSummaryDTO $row): string => $row->id, $page->rows));
        $this->assertSame('Rol', $page->rows[0]->title);
        $this->assertSame(['Eva'], $page->rows[0]->people);
        $this->assertSame('Primera línea segunda', $page->rows[0]->preview);
        $this->assertTrue($page->rows[0]->unread);
        $this->assertFalse($page->rows[1]->unread);
        $this->assertTrue($page->rows[1]->previewMine);

        $this->assertSame([$newer->value], array_map(static fn (ConversationSummaryDTO $row): string => $row->id, $this->reader->inbox($ana, 1, true)->rows));
        $this->assertSame(0, $this->reader->inbox($this->person('Fuera'), 1, false)->total);
    }

    public function test_anonymizing_takes_the_text_and_the_account_out_of_every_conversation(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $eva = $this->person('Eva');
        $pair = $this->messages->start($ana, null, [$this->handle($luis)], 'Secreto');
        $alone = $this->messages->start($ana, null, [$this->handle($eva)], 'Otro');
        $this->messages->leave($eva, $alone);

        app(UserServiceInterface::class)->anonymize((string) $ana->id);

        $this->assertSame(0, MessagingEntryModel::query()->whereNotNull('body')->where('author_user_id', $ana->id)->count());
        $this->assertFalse(MessagingConversationModel::query()->whereKey($alone->value)->exists());
        $thread = $this->reader->thread($luis, $pair);
        $this->assertSame(EntryDTO::DELETED, $thread->entries[0]->state);
        $this->assertSame('left', $thread->entries[1]->kind);
        $this->assertTrue($thread->entries[1]->subject?->erased);
        $this->assertSame(0, DB::table('messaging_reads')->where('user_id', $ana->id)->count());
        $this->assertSame(0, DB::table('messaging_starts')->where('user_id', $ana->id)->count());
    }

    public function test_the_people_search_looks_only_at_public_names_of_people_one_may_write_to(): void
    {
        $ana = $this->person('Ana');
        $match = $this->person('Martina Rol');
        $hidden = $this->person('Martín Oculto', ProfileVisibility::Hidden);
        $byAccount = $this->person('Otra persona');
        $byAccount->forceFill(['name' => 'martina-cuenta', 'email' => 'martina@example.com'])->save();

        $people = app(MessagingPeopleInterface::class);
        $found = $people->search($ana, 'mart');

        $this->assertSame(['Martina Rol'], array_map(static fn ($person): string => $person->name, $found));
        $this->assertSame($this->handle($match), $found[0]->handle);
        $this->assertSame([], $people->search($ana, 'm'));
        $this->assertSame([], $people->search($ana, 'ana'));
        $this->assertSame([], $people->search($ana, 'example.com'));
        $this->assertNull($people->byHandle($ana, $this->handle($hidden)));
    }

    private function person(string $name, ProfileVisibility $visibility = ProfileVisibility::Public): UserModel
    {
        $user = UserModel::factory()->create(['display_name' => $name, 'email_verified_at' => now()]);
        UserProfileModel::query()->whereKey($user->id)->update(['visibility' => $visibility->value]);

        return $user;
    }

    private function handle(UserModel $user): string
    {
        return (string) UserProfileModel::query()->whereKey($user->id)->value('handle');
    }

    private function readThrough(ConversationId $id, UserModel $user): int
    {
        return (int) DB::table('messaging_reads')->where('conversation_id', $id->value)->where('user_id', $user->id)->value('read_through');
    }

    private function assertRefused(string $reason, callable $action): void
    {
        try {
            $action();
            $this->fail("Expected the refusal \"{$reason}\".");
        } catch (ConversationRefusedException $e) {
            $this->assertSame($reason, $e->reason);
        }
    }
}
