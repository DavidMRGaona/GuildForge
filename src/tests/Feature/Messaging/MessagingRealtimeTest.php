<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging;

use App\Application\Impersonation\Services\ImpersonationServiceInterface;
use App\Application\Mail\DTOs\MailCategoryDTO;
use App\Application\Mail\Services\MailCategoryRegistryInterface;
use App\Application\Messaging\Services\ConversationContextRegistryInterface;
use App\Application\Messaging\Services\ConversationPartyRegistryInterface;
use App\Application\Messaging\Services\ConversationServiceInterface;
use App\Application\Messaging\Services\MessageModerationInterface;
use App\Application\Messaging\Services\MessageReportsInterface;
use App\Application\Messaging\Services\MessagingSettingsServiceInterface;
use App\Application\Messaging\Services\PrivateMessagesInterface;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Domain\Messaging\Enums\MessagingOpenTo;
use App\Domain\Messaging\Enums\ReportReason;
use App\Domain\Messaging\ValueObjects\ConversationId;
use App\Domain\Messaging\ValueObjects\ParticipantRef;
use App\Infrastructure\Messaging\Realtime\ConversationRealtimeChannel;
use App\Infrastructure\Messaging\Realtime\MessagesRealtimeChannel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingEntryModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingReportModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserProfileModel;
use App\Infrastructure\Realtime\RealtimeBroadcast;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Authorization\CreatesUsersWithPermissions;
use Tests\Support\Messaging\FakeConversationContext;
use Tests\Support\Messaging\FakeConversationParty;
use Tests\Support\Realtime\EnablesRealtime;
use Tests\TestCase;

/**
 * Private messages in real time (core#907): who may listen to a conversation (the page's own rule)
 * and to their inbox, and what travels: numbers only, never a word of a message.
 */
final class MessagingRealtimeTest extends TestCase
{
    use CreatesUsersWithPermissions;
    use EnablesRealtime;
    use LazilyRefreshDatabase;

    private const string SOCKET = '1234.5678';

    private PrivateMessagesInterface $messages;

    private int $since = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // Before anything resolves the publisher, which keeps the dispatcher it was built with
        Event::fake([RealtimeBroadcast::class]);
        $this->enableRealtime();
        app(MessagingSettingsServiceInterface::class)->save(MessagingOpenTo::PublicNames);
        $this->messages = app(PrivateMessagesInterface::class);
    }

    public function test_a_participant_listens_to_the_conversation_and_an_outsider_never_does(): void
    {
        [$ana, $luis, $id] = $this->conversation();
        $eva = $this->person('Eva');
        $channel = 'private-'.ConversationRealtimeChannel::for($id->value);

        $this->subscribe($luis, $channel)->assertOk()->assertExactJson(['auth' => $this->expectedRealtimeAuth(self::SOCKET, $channel)]);
        $this->subscribe($ana, $channel)->assertOk();
        $this->subscribe($eva, $channel)->assertForbidden();
        $this->subscribe($eva, 'private-core.conversations.0193b3a4-0000-7000-8000-000000000000')->assertForbidden();
        $this->subscribe($eva, 'private-core.conversations.not-a-uuid')->assertForbidden();
    }

    public function test_whoever_left_no_longer_listens(): void
    {
        [, $luis, $id] = $this->conversation();
        $this->messages->leave($luis, $id);

        $this->subscribe($luis, 'private-'.ConversationRealtimeChannel::for($id->value))->assertForbidden();
    }

    public function test_a_party_member_listens_while_a_member_and_not_after(): void
    {
        [$director, $codirector, $party] = $this->contextConversation();
        $id = (string) MessagingEntryModel::query()->value('conversation_id');
        $channel = 'private-'.ConversationRealtimeChannel::for($id);

        $this->subscribe($codirector, $channel)->assertOk();

        $party->members['c1'] = [(string) $director->id];
        // Each request reads membership again
        $this->app->forgetScopedInstances();
        $this->subscribe($codirector, $channel)->assertForbidden();
    }

    public function test_each_account_listens_only_to_its_own_inbox(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');

        $this->subscribe($ana, 'private-'.MessagesRealtimeChannel::for((string) $ana->id))->assertOk();
        $this->subscribe($ana, 'private-'.MessagesRealtimeChannel::for((string) $luis->id))->assertForbidden();
    }

    public function test_nothing_is_listened_to_while_impersonating(): void
    {
        [, $luis, $id] = $this->conversation();
        $admin = UserModel::factory()->admin()->create(['display_name' => 'Admin']);
        $this->actingAs($admin);
        $this->app->make(ImpersonationServiceInterface::class)->start($admin, $luis, ImpersonationMode::Simulate);

        foreach (['private-'.ConversationRealtimeChannel::for($id->value), 'private-'.MessagesRealtimeChannel::for((string) $luis->id)] as $channel) {
            $this->postJson(route('realtime.auth'), ['socket_id' => self::SOCKET, 'channel_name' => $channel])->assertForbidden();
        }
    }

    public function test_a_message_announces_its_number_to_the_conversation_and_the_inbox_of_every_reader(): void
    {
        [$ana, $luis, $id] = $this->conversation();
        $this->watch();

        $entry = $this->messages->post($ana, $id, 'Un secreto');

        $this->assertBroadcast(ConversationRealtimeChannel::for($id->value), ConversationRealtimeChannel::ENTRY_CREATED, ['number' => $entry->number]);
        $this->assertBroadcast(MessagesRealtimeChannel::for((string) $ana->id), MessagesRealtimeChannel::INBOX_CHANGED, []);
        $this->assertBroadcast(MessagesRealtimeChannel::for((string) $luis->id), MessagesRealtimeChannel::INBOX_CHANGED, []);
        $this->assertNothingSays('Un secreto');
    }

    public function test_the_first_message_of_a_conversation_announces_it_to_every_inbox(): void
    {
        [$ana, $luis, $id] = $this->conversation();

        $this->assertBroadcast(ConversationRealtimeChannel::for($id->value), ConversationRealtimeChannel::ENTRY_CREATED, ['number' => 1]);
        $this->assertBroadcast(MessagesRealtimeChannel::for((string) $luis->id), MessagesRealtimeChannel::INBOX_CHANGED, []);
        $this->assertBroadcast(MessagesRealtimeChannel::for((string) $ana->id), MessagesRealtimeChannel::INBOX_CHANGED, []);
    }

    public function test_deleting_or_hiding_a_message_announces_the_change_of_its_number(): void
    {
        [$ana, $luis, $id] = $this->conversation();
        $second = $this->messages->post($ana, $id, 'Me arrepiento');
        $third = $this->messages->post($ana, $id, 'Publicidad');
        $this->messages->post($ana, $id, 'Para que haya contexto');
        app(MessageReportsInterface::class)->report($luis, $third->id, ReportReason::Spam, null);
        $this->watch();

        $this->messages->deleteMessage($ana, $second->id);
        $moderator = $this->editorWithPermissions([MessageModerationInterface::PERMISSION]);
        app(MessageModerationInterface::class)->hide((string) $moderator->id, (string) MessagingReportModel::query()->value('id'), 'No');

        $this->assertBroadcast(ConversationRealtimeChannel::for($id->value), ConversationRealtimeChannel::ENTRY_CHANGED, ['number' => $second->number]);
        $this->assertBroadcast(ConversationRealtimeChannel::for($id->value), ConversationRealtimeChannel::ENTRY_CHANGED, ['number' => $third->number]);
    }

    public function test_reading_tells_only_the_readers_own_inbox(): void
    {
        [, $luis, $id] = $this->conversation();
        $this->watch();

        $this->messages->markRead($luis, $id, 1);

        $this->assertBroadcast(MessagesRealtimeChannel::for((string) $luis->id), MessagesRealtimeChannel::INBOX_CHANGED, []);
        $this->assertSame(['private-'.MessagesRealtimeChannel::for((string) $luis->id)], array_map(static fn (RealtimeBroadcast $message): string => $message->broadcastOn()->name, $this->sent()));
    }

    public function test_notes_of_joining_leaving_and_closing_are_announced_like_entries(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $eva = $this->person('Eva');
        $id = $this->messages->start($ana, 'Grupo', [$this->handle($luis)], 'Hola');
        $this->watch();

        $this->messages->addPeople($ana, $id, [$this->handle($eva)]);
        $this->assertBroadcast(ConversationRealtimeChannel::for($id->value), ConversationRealtimeChannel::ENTRY_CREATED, ['number' => 2]);
        $this->assertBroadcast(MessagesRealtimeChannel::for((string) $eva->id), MessagesRealtimeChannel::INBOX_CHANGED, []);

        $this->messages->leave($luis, $id);
        $this->assertBroadcast(ConversationRealtimeChannel::for($id->value), ConversationRealtimeChannel::ENTRY_CREATED, ['number' => 3]);
        // Whoever left sees their inbox change too
        $this->assertBroadcast(MessagesRealtimeChannel::for((string) $luis->id), MessagesRealtimeChannel::INBOX_CHANGED, []);
    }

    public function test_closing_a_context_conversation_is_announced(): void
    {
        $this->contextConversation();
        $id = (string) MessagingEntryModel::query()->value('conversation_id');
        $this->watch();

        app(ConversationServiceInterface::class)->close('example.request', 'r1', 'Aceptada');

        $this->assertBroadcast(ConversationRealtimeChannel::for($id), ConversationRealtimeChannel::ENTRY_CREATED, ['number' => 2]);
    }

    public function test_a_write_rolled_back_announces_nothing(): void
    {
        [$ana, , $id] = $this->conversation();
        $this->watch();

        try {
            DB::transaction(function () use ($ana, $id): void {
                $this->messages->post($ana, $id, 'Se deshace');

                throw new RuntimeException('The caller changed its mind');
            });
        } catch (RuntimeException) {
            // As a module's write that fails after posting
        }

        $this->assertSame([], $this->sent());
    }

    public function test_nothing_is_announced_without_real_time(): void
    {
        config(['broadcasting.default' => 'log']);
        $this->watch();

        $this->conversation();

        $this->assertSame([], $this->sent());
    }

    public function test_the_pages_name_the_channels_only_with_real_time(): void
    {
        [, $luis, $id] = $this->conversation();

        $this->actingAs($luis)->get('/mensajes/'.$id->value)->assertInertia(fn (Assert $page) => $page
            ->where('messaging.channel', MessagesRealtimeChannel::for((string) $luis->id))
            ->where('thread.channel', ConversationRealtimeChannel::for($id->value)));

        config(['broadcasting.default' => 'log']);
        $this->actingAs($luis)->get('/mensajes/'.$id->value)->assertInertia(fn (Assert $page) => $page
            ->where('messaging.channel', null)
            ->where('thread.channel', null));
    }

    public function test_the_first_message_of_a_context_answers_with_the_new_channel(): void
    {
        $this->contextConversation(post: false);
        $ana = UserModel::query()->where('display_name', 'Ana')->sole();

        $answer = $this->actingAs($ana)->postJson(route('messages.context.post', ['type' => 'example.request', 'contextId' => 'r1']), ['body' => 'Hola'])->assertCreated();

        $id = (string) MessagingEntryModel::query()->value('conversation_id');
        $this->assertSame(ConversationRealtimeChannel::for($id), $answer->json('channel'));
    }

    /** Only what is sent from now on counts */
    private function watch(): void
    {
        $this->since = count(Event::dispatched(RealtimeBroadcast::class));
    }

    /**
     * @return list<RealtimeBroadcast>
     */
    private function sent(): array
    {
        return array_values(array_slice(Event::dispatched(RealtimeBroadcast::class)->map(static fn (array $call): mixed => $call[0])->all(), $this->since));
    }

    /**
     * @param  array<string, int>  $payload
     */
    private function assertBroadcast(string $channel, string $event, array $payload): void
    {
        $this->assertNotEmpty(array_filter($this->sent(), static fn (RealtimeBroadcast $message): bool => $message->broadcastOn()->name === 'private-'.$channel
            && $message->broadcastAs() === $event
            && $message->broadcastWith() === $payload), "Nothing {$event} on {$channel}");
    }

    private function assertNothingSays(string $text): void
    {
        foreach ($this->sent() as $message) {
            $this->assertStringNotContainsString($text, json_encode($message->broadcastWith(), JSON_THROW_ON_ERROR));
        }
    }

    /**
     * @return TestResponse<Response>
     */
    private function subscribe(UserModel $user, string $channel): TestResponse
    {
        return $this->actingAs($user)->postJson(route('realtime.auth'), ['socket_id' => self::SOCKET, 'channel_name' => $channel]);
    }

    /**
     * @return array{UserModel, UserModel, ConversationId}
     */
    private function conversation(): array
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');

        return [$ana, $luis, $this->messages->start($ana, null, [$this->handle($luis)], 'Hola')];
    }

    /**
     * A request with its applicant (Ana) and a direction of two (Luis, Eva), opened by Ana.
     *
     * @return array{UserModel, UserModel, FakeConversationParty}
     */
    private function contextConversation(bool $post = true): array
    {
        $context = new FakeConversationContext;
        $party = new FakeConversationParty;
        $this->app->instance(FakeConversationContext::class, $context);
        $this->app->instance(FakeConversationParty::class, $party);
        app(ConversationContextRegistryInterface::class)->register(FakeConversationContext::class, 'example');
        app(ConversationPartyRegistryInterface::class)->register(FakeConversationParty::class, 'example');
        app(MailCategoryRegistryInterface::class)->register(
            MailCategoryDTO::optional(key: 'example.requests', section: 'Example', label: 'Requests', description: 'D', site: true),
            'example',
        );
        $ana = UserModel::factory()->create(['display_name' => 'Ana', 'email_verified_at' => now()]);
        $director = UserModel::factory()->create(['display_name' => 'Luis', 'email_verified_at' => now()]);
        $codirector = UserModel::factory()->create(['display_name' => 'Eva', 'email_verified_at' => now()]);
        $party->members['c1'] = [(string) $director->id, (string) $codirector->id];
        $party->labels['c1'] = 'La dirección';
        $context->participants['r1'] = [ParticipantRef::account((string) $ana->id), ParticipantRef::party('example.direction', 'c1')];
        $context->titles['r1'] = 'Solicitud';

        if ($post) {
            $this->messages->postInContext($ana, 'example.request', 'r1', 'Hola');
        }

        return [$director, $codirector, $party];
    }

    private function person(string $name): UserModel
    {
        $user = UserModel::factory()->create(['display_name' => $name, 'email_verified_at' => now()]);
        UserProfileModel::query()->whereKey($user->id)->update(['visibility' => 'public']);

        return $user;
    }

    private function handle(UserModel $user): string
    {
        return (string) UserProfileModel::query()->whereKey($user->id)->value('handle');
    }
}
