<?php

declare(strict_types=1);

namespace Tests\Feature\Analytics\Usage;

use App\Application\Analytics\DTOs\UsageEventDTO;
use App\Application\Mail\DTOs\MailCategoryDTO;
use App\Application\Mail\Services\MailCategoryRegistryInterface;
use App\Application\Messaging\Services\ConversationContextRegistryInterface;
use App\Application\Messaging\Services\ConversationPartyRegistryInterface;
use App\Application\Messaging\Services\ConversationServiceInterface;
use App\Application\Messaging\Services\MessagingSettingsServiceInterface;
use App\Domain\Messaging\Enums\MessagingOpenTo;
use App\Domain\Messaging\ValueObjects\ParticipantRef;
use App\Domain\Profiles\ProfileVisibility;
use App\Infrastructure\Analytics\Usage\SendUsageEventsJob;
use App\Infrastructure\Analytics\Usage\UsageEventBuffer;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingConversationModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserProfileModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Analytics\EnablesAnalytics;
use Tests\Support\Analytics\InteractsWithUsageEvents;
use Tests\Support\Messaging\FakeConversationContext;
use Tests\Support\Messaging\FakeConversationParty;
use Tests\TestCase;

/**
 * Starting a private conversation counts, and only that: never the conversation, its title, its text
 * nor who takes part (core#945).
 */
final class CoreMessagingUsageEventsTest extends TestCase
{
    use EnablesAnalytics;
    use InteractsWithUsageEvents;
    use LazilyRefreshDatabase;

    private FakeConversationContext $context;

    private UserModel $ana;

    private UserModel $director;

    protected function setUp(): void
    {
        parent::setUp();

        app(MessagingSettingsServiceInterface::class)->save(MessagingOpenTo::PublicNames);
        $this->context = new FakeConversationContext;
        $party = new FakeConversationParty;
        $this->app->instance(FakeConversationContext::class, $this->context);
        $this->app->instance(FakeConversationParty::class, $party);
        app(ConversationContextRegistryInterface::class)->register(FakeConversationContext::class, 'example');
        app(ConversationPartyRegistryInterface::class)->register(FakeConversationParty::class, 'example');
        app(MailCategoryRegistryInterface::class)->register(
            MailCategoryDTO::optional(key: 'example.requests', section: 'Example', label: 'Requests', description: 'D', site: true),
            'example',
        );

        $this->ana = $this->person('Ana');
        $this->director = $this->person('Luis');
        $party->members['c1'] = [(string) $this->director->id];
        $this->context->participants['r1'] = [ParticipantRef::account((string) $this->ana->id), ParticipantRef::party('example.direction', 'c1')];
    }

    public function test_starting_a_free_conversation_counts_once_with_no_title_text_or_people(): void
    {
        $usage = $this->fakeUsageEvents();

        $this->actingAs($this->ana)->post('/mensajes', [
            'title' => 'Partida secreta',
            'recipients' => [$this->handle($this->director)],
            'body' => 'Texto privado',
        ])->assertRedirect();

        $usage->assertRecorded('core.conversation.started', ['kind' => 'free']);
        $usage->assertNothingUndeclared();
    }

    public function test_replying_adds_nothing_and_a_refused_start_counts_nothing(): void
    {
        $usage = $this->fakeUsageEvents();
        $hidden = $this->person('Oculta', ProfileVisibility::Hidden);

        $this->actingAs($this->ana)->post('/mensajes', ['recipients' => [$this->handle($hidden)], 'body' => 'Hola'])->assertSessionHasErrors();
        $this->actingAs($this->ana)->postJson('/mensajes', ['recipients' => ['nadie-nunca'], 'body' => 'Hola'])->assertUnprocessable();
        $usage->assertNothingRecorded();

        $this->actingAs($this->ana)->post('/mensajes', ['recipients' => [$this->handle($this->director)], 'body' => 'Hola'])->assertRedirect();
        $id = (string) MessagingConversationModel::query()->value('id');
        $this->actingAs($this->director)->post('/mensajes/'.$id, ['body' => 'Respuesta'])->assertRedirect();

        $usage->assertRecorded('core.conversation.started', ['kind' => 'free']);
    }

    public function test_the_first_message_about_a_thing_counts_once_and_the_next_ones_never(): void
    {
        $usage = $this->fakeUsageEvents();

        $this->actingAs($this->ana)->postJson('/mensajes/contexto/example.request/r1', ['body' => 'Hola'])->assertCreated();
        $this->actingAs($this->director)->postJson('/mensajes/contexto/example.request/r1', ['body' => 'Respuesta'])->assertCreated();
        $this->actingAs($this->ana)->postJson('/mensajes/contexto/example.request/r1', ['body' => 'Otra'])->assertCreated();

        $usage->assertRecorded('core.conversation.started', ['kind' => 'context']);
        $usage->assertNothingUndeclared();
    }

    public function test_a_stranger_or_a_module_opening_it_counts_nothing(): void
    {
        $usage = $this->fakeUsageEvents();

        $this->actingAs($this->person('Fuera'))->postJson('/mensajes/contexto/example.request/r1', ['body' => 'Hola'])->assertNotFound();
        $this->actingAs($this->ana)->postJson('/mensajes/contexto/example.unknown/r1', ['body' => 'Hola'])->assertNotFound();
        // A module creating the conversation for its thing is not a person starting one
        app(ConversationServiceInterface::class)->open('example.request', 'r1');

        $this->assertSame(1, MessagingConversationModel::query()->count());
        $usage->assertNothingRecorded();
    }

    public function test_a_message_that_is_refused_takes_the_new_conversation_and_its_count_back(): void
    {
        $usage = $this->fakeUsageEvents();

        $this->actingAs($this->ana)->postJson('/mensajes/contexto/example.request/r1', ['body' => str_repeat('a', 100000)])->assertUnprocessable();

        $this->assertSame(0, MessagingConversationModel::query()->count());
        $usage->assertNothingRecorded();
    }

    public function test_the_requests_to_messages_leave_with_the_fixed_address_and_nothing_of_the_conversation(): void
    {
        Queue::fake();
        $this->enableAnalytics();

        $this->actingAs($this->ana)->post('/mensajes', [
            'title' => 'Partida secreta',
            'recipients' => [$this->handle($this->director)],
            'body' => 'Texto privado',
        ])->assertRedirect();
        app(UsageEventBuffer::class)->release();

        $events = [];
        foreach (Queue::pushed(SendUsageEventsJob::class) as $job) {
            array_push($events, ...$job->events);
        }
        $started = array_values(array_filter($events, static fn (UsageEventDTO $event): bool => $event->name === 'core.conversation.started'));

        $this->assertCount(1, $started);
        $this->assertSame('/_server/core', $started[0]->url);
        $this->assertSame('free', $started[0]->data['kind']);
        $encoded = json_encode($started[0], JSON_THROW_ON_ERROR);
        foreach (['Partida secreta', 'Texto privado', $this->handle($this->director), (string) $this->ana->id, (string) $this->director->id] as $private) {
            $this->assertStringNotContainsString($private, $encoded);
        }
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
}
