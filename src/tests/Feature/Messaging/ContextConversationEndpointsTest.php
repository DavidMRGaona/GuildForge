<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging;

use App\Application\Impersonation\Services\ImpersonationServiceInterface;
use App\Application\Mail\DTOs\MailCategoryDTO;
use App\Application\Mail\Services\MailCategoryRegistryInterface;
use App\Application\Messaging\Services\ConversationContextRegistryInterface;
use App\Application\Messaging\Services\ConversationPartyRegistryInterface;
use App\Application\Messaging\Services\ConversationServiceInterface;
use App\Application\Messaging\Services\ConversationViewInterface;
use App\Application\Messaging\Services\MessagingErasureInterface;
use App\Application\Messaging\Services\MessagingLinksInterface;
use App\Application\Messaging\Services\MessagingSettingsServiceInterface;
use App\Application\Messaging\Services\PrivateMessagesInterface;
use App\Application\SiteNotifications\Services\SiteNotificationServiceInterface;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Domain\Messaging\Enums\MessagingOpenTo;
use App\Domain\Messaging\ValueObjects\ParticipantRef;
use App\Domain\Profiles\ProfileVisibility;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingConversationModel;
use App\Infrastructure\Persistence\Eloquent\Models\SiteNotificationModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserProfileModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\Messaging\FakeConversationContext;
use Tests\Support\Messaging\FakeConversationParty;
use Tests\TestCase;

/**
 * The browser side of conversations about modules' things (core#905): the first message route, the
 * embedded handle, «Enviar un mensaje», closing, pruning and anonymizing.
 */
final class ContextConversationEndpointsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private FakeConversationContext $context;

    private FakeConversationParty $party;

    private UserModel $ana;

    private UserModel $director;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = new FakeConversationContext;
        $this->party = new FakeConversationParty;
        $this->app->instance(FakeConversationContext::class, $this->context);
        $this->app->instance(FakeConversationParty::class, $this->party);
        app(ConversationContextRegistryInterface::class)->register(FakeConversationContext::class, 'example');
        app(ConversationPartyRegistryInterface::class)->register(FakeConversationParty::class, 'example');
        app(MailCategoryRegistryInterface::class)->register(
            MailCategoryDTO::optional(key: 'example.requests', section: 'Example', label: 'Requests', description: 'D', site: true),
            'example',
        );

        $this->ana = $this->person('Ana');
        $this->director = $this->person('Luis');
        $this->party->members['c1'] = [(string) $this->director->id];
        $this->context->participants['r1'] = [ParticipantRef::account((string) $this->ana->id), ParticipantRef::party('example.direction', 'c1')];
    }

    public function test_the_first_message_opens_the_conversation_and_names_it(): void
    {
        $response = $this->actingAs($this->ana)
            ->postJson('/mensajes/contexto/example.request/r1', ['body' => 'Hola'])
            ->assertCreated()
            ->assertHeader('Cache-Control', 'no-store, private');

        $id = (string) MessagingConversationModel::query()->value('id');
        $response->assertJsonPath('conversationId', $id)->assertJsonPath('entry.number', 1);

        $this->actingAs($this->director)
            ->get('/mensajes/'.$id)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('conversation.kind', 'context')
                ->where('conversation.contextLabel', 'Solicitud de prueba')
                ->where('conversation.contextUrl', '/solicitudes/r1')
                ->where('conversation.others.0.name', 'Ana')
                ->where('canAddPeople', false)
                ->where('canBlock', false));
    }

    public function test_a_stranger_and_an_impersonating_administrator_get_nothing(): void
    {
        $stranger = $this->person('Fuera');
        $this->actingAs($stranger)->postJson('/mensajes/contexto/example.request/r1', ['body' => 'Hola'])->assertNotFound();
        $this->actingAs($stranger)->postJson('/mensajes/contexto/example.unknown/r1', ['body' => 'Hola'])->assertNotFound();
        $this->assertSame(0, MessagingConversationModel::query()->count());

        $admin = UserModel::factory()->admin()->create();
        $this->actingAs($admin);
        app(ImpersonationServiceInterface::class)->start($admin, $this->ana, ImpersonationMode::Simulate);
        $this->postJson('/mensajes/contexto/example.request/r1', ['body' => 'Hola'])->assertForbidden()->assertJsonPath('error', 'impersonating');
    }

    public function test_the_embedded_handle_is_only_for_those_the_thing_counts(): void
    {
        $view = app(ConversationViewInterface::class);

        $before = $view->forContext('example.request', 'r1', $this->director);
        $this->assertNotNull($before);
        $this->assertNull($before->conversationId);
        $this->assertSame('La dirección de prueba', $before->signature);
        $this->assertTrue($before->canWrite);
        $this->assertNull($view->forContext('example.request', 'r1', $this->person('Fuera')));
        $this->assertNull($view->forContext('example.unknown', 'r1', $this->ana));

        app(PrivateMessagesInterface::class)->postInContext($this->ana, 'example.request', 'r1', 'Hola');
        $this->app->forgetScopedInstances();

        $after = app(ConversationViewInterface::class)->forContext('example.request', 'r1', $this->director);
        $this->assertNotNull($after);
        $this->assertSame(MessagingConversationModel::query()->value('id'), $after->conversationId);
        $this->assertSame(1, $after->unread);
    }

    public function test_a_party_with_nobody_leaves_the_first_message_refused_with_its_reason(): void
    {
        $this->party->members['c1'] = [];

        $handle = app(ConversationViewInterface::class)->forContext('example.request', 'r1', $this->ana);

        $this->assertNotNull($handle);
        $this->assertFalse($handle->canWrite);
        $this->assertSame('Ahora mismo nadie puede leer esta conversación.', $handle->refusal);
    }

    public function test_a_thread_is_never_signed_with_a_name_of_no_break_spaces(): void
    {
        $this->ana->forceFill(['display_name' => "\u{00A0}"])->save();

        $handle = app(ConversationViewInterface::class)->forContext('example.request', 'r1', $this->ana);

        $this->assertSame(__('messaging.people.unnamed'), $handle?->signature);
    }

    public function test_message_links_go_only_to_people_one_could_write_to(): void
    {
        $links = app(MessagingLinksInterface::class);
        $hidden = $this->person('Oculta', ProfileVisibility::Hidden);

        app(MessagingSettingsServiceInterface::class)->save(MessagingOpenTo::Off);
        $this->assertSame([(string) $this->director->id => null], $links->startUrlsFor($this->ana, [(string) $this->director->id]));

        app(MessagingSettingsServiceInterface::class)->save(MessagingOpenTo::PublicNames);
        $handle = (string) UserProfileModel::query()->whereKey($this->director->id)->value('handle');
        $this->assertSame([
            (string) $this->director->id => '/mensajes/nueva?para='.$handle,
            (string) $hidden->id => null,
            (string) $this->ana->id => null,
        ], $links->startUrlsFor($this->ana, [(string) $this->director->id, (string) $hidden->id, (string) $this->ana->id]));

        // The public profile offers it to others, never to its owner
        $this->actingAs($this->ana)->get('/miembros/'.$handle)->assertInertia(fn (Assert $page) => $page->where('profile.header.messageUrl', '/mensajes/nueva?para='.$handle));
        $this->actingAs($this->director)->get('/miembros/'.$handle)->assertInertia(fn (Assert $page) => $page->where('profile.header.messageUrl', null));
    }

    public function test_closed_conversations_go_after_180_days_with_their_notices(): void
    {
        app(PrivateMessagesInterface::class)->postInContext($this->ana, 'example.request', 'r1', 'Hola');
        $id = (string) MessagingConversationModel::query()->value('id');
        $this->assertSame(1, SiteNotificationModel::query()->where('subject_id', $id)->count());
        app(ConversationServiceInterface::class)->close('example.request', 'r1', 'accepted');

        $this->assertSame(0, Artisan::call('messages:prune'));
        $this->assertSame(1, MessagingConversationModel::query()->count());

        $this->travelTo(Carbon::now()->addDays(181));
        $this->assertSame(0, Artisan::call('messages:prune'));
        $this->assertSame(0, MessagingConversationModel::query()->count());
        $this->assertSame(0, SiteNotificationModel::query()->where('subject_id', $id)->count());
    }

    public function test_anonymizing_the_other_side_takes_the_whole_conversation_away(): void
    {
        app(PrivateMessagesInterface::class)->postInContext($this->ana, 'example.request', 'r1', 'Hola');
        app(PrivateMessagesInterface::class)->postInContext($this->director, 'example.request', 'r1', 'Bienvenida');
        $id = (string) MessagingConversationModel::query()->value('id');

        app(MessagingErasureInterface::class)->forget((string) $this->ana->id);

        $this->assertSame(0, MessagingConversationModel::query()->count());
        $this->assertSame(0, app(SiteNotificationServiceInterface::class)->markSubjectReadFor((string) $this->director->id, 'core.conversation', $id));
    }

    private function person(string $name, ProfileVisibility $visibility = ProfileVisibility::Public): UserModel
    {
        $user = UserModel::factory()->create(['display_name' => $name, 'email_verified_at' => now()]);
        UserProfileModel::query()->whereKey($user->id)->update(['visibility' => $visibility->value]);

        return $user;
    }
}
