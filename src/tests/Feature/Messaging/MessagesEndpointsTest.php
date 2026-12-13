<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging;

use App\Application\Impersonation\Services\ImpersonationServiceInterface;
use App\Application\Messaging\Services\MessagingSettingsServiceInterface;
use App\Application\Messaging\Services\PrivateMessagesInterface;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Domain\Messaging\Enums\MessagingOpenTo;
use App\Domain\Messaging\MessagingRules;
use App\Domain\Messaging\ValueObjects\ConversationId;
use App\Domain\Profiles\ProfileVisibility;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\KeepOutOfSearchEngines;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingConversationModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingEntryModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserProfileModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The private messages routes (core#902): only participants get anything of a conversation, nothing
 * at all while impersonating, never anybody's account id or email, and per-account limits.
 */
final class MessagesEndpointsTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(MessagingSettingsServiceInterface::class)->save(MessagingOpenTo::PublicNames);
    }

    public function test_guests_are_sent_to_sign_in(): void
    {
        $this->get('/mensajes')->assertRedirect(route('login'));
        $this->getJson('/mensajes/contador')->assertUnauthorized();
    }

    public function test_the_inbox_lists_ones_conversations_and_is_never_indexed(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $id = $this->start($ana, $luis, 'Hola');

        $this->actingAs($luis)
            ->get('/mensajes')
            ->assertOk()
            ->assertHeader('X-Robots-Tag', KeepOutOfSearchEngines::VALUE)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Messaging/Index')
                ->where('canStart', true)
                ->where('conversations.meta.total', 1)
                ->where('conversations.data.0.id', $id->value)
                ->where('conversations.data.0.people', ['Ana'])
                ->where('conversations.data.0.unread', true)
                ->where('messaging.unread', 1));
    }

    public function test_opening_a_conversation_reads_it(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $id = $this->start($ana, $luis, 'Hola https://example.com');

        $this->actingAs($luis)
            ->get('/mensajes/'.$id->value)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Messaging/Show')
                ->where('conversation.others.0.name', 'Ana')
                ->where('thread.entries.0.lines.0.1.href', 'https://example.com')
                ->where('thread.canWrite', true)
                ->where('roomLeft', 8)
                ->where('canMute', true)
                ->where('muted', false)
                ->where('messaging.unread', 0));
    }

    public function test_nobody_outside_a_conversation_gets_anything_of_it(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $id = $this->start($ana, $luis, 'Hola');
        $entry = (string) MessagingEntryModel::query()->value('id');
        $admin = UserModel::factory()->admin()->create(['display_name' => 'Admin']);

        $this->actingAs($admin);
        $missing = $this->get('/mensajes/'.ConversationId::generate()->value)->assertNotFound()->getContent();
        $this->assertSame($missing, $this->get('/mensajes/'.$id->value)->assertNotFound()->getContent());
        $this->getJson('/mensajes/'.$id->value.'/entradas')->assertNotFound();
        $this->postJson('/mensajes/'.$id->value, ['body' => 'Intruso'])->assertNotFound();
        $this->postJson('/mensajes/'.$id->value.'/leido', ['through' => 1])->assertNotFound();
        $this->postJson('/mensajes/'.$id->value.'/salir')->assertNotFound();
        $this->deleteJson('/mensajes/entradas/'.$entry)->assertNotFound();
        $this->getJson('/mensajes/personas?q=ana&conversacion='.$id->value)->assertNotFound();
        $this->postJson('/mensajes/'.$id->value.'/silenciar')->assertNotFound();
        $this->deleteJson('/mensajes/'.$id->value.'/silenciar')->assertNotFound();

        $this->assertSame(1, MessagingEntryModel::query()->count());
    }

    public function test_starting_a_conversation_names_people_by_their_profile_address(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');

        $response = $this->actingAs($ana)->post('/mensajes', [
            'title' => 'Partida',
            'recipients' => [$this->handle($luis)],
            'body' => 'Hola',
        ]);

        $id = (string) MessagingConversationModel::query()->value('id');
        $response->assertRedirect('/mensajes/'.$id);
    }

    public function test_refusals_name_nobody(): void
    {
        $ana = $this->person('Ana');
        $hidden = $this->person('Oculta', ProfileVisibility::Hidden);

        $this->actingAs($ana)
            ->from('/mensajes/nueva')
            ->post('/mensajes', ['recipients' => [$this->handle($hidden)], 'body' => 'Hola'])
            ->assertRedirect('/mensajes/nueva')
            ->assertSessionHasErrors(['recipients' => __('messaging.refusals.unavailable_people')]);

        $this->postJson('/mensajes', ['recipients' => ['nadie-nunca'], 'body' => 'Hola'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.recipients.0', __('messaging.refusals.unavailable_people'));
    }

    public function test_writing_reading_and_deleting_go_through_json_without_anybodys_account(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $id = $this->start($ana, $luis, 'Hola');

        $posted = $this->actingAs($luis)
            ->postJson('/mensajes/'.$id->value, ['body' => "Buenas\n\ntarde"])
            ->assertCreated()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('entry.number', 2)
            ->assertJsonPath('entry.mine', true)
            ->assertJsonPath('entry.canDelete', true);

        $page = $this->getJson('/mensajes/'.$id->value.'/entradas?despues=0')->assertOk();
        $page->assertJsonPath('lastNumber', 2)->assertJsonCount(2, 'entries');
        foreach ([$posted->getContent(), $page->getContent()] as $json) {
            $this->assertStringNotContainsString((string) $ana->id, (string) $json);
            $this->assertStringNotContainsString((string) $luis->id, (string) $json);
            $this->assertStringNotContainsString($ana->email, (string) $json);
            $this->assertStringNotContainsString($ana->name, (string) $json);
        }

        $this->postJson('/mensajes/'.$id->value.'/leido', ['through' => 2])->assertNoContent();
        $this->getJson('/mensajes/contador')->assertOk()->assertExactJson(['unread' => 0]);

        $this->deleteJson('/mensajes/entradas/'.$posted->json('entry.id'))
            ->assertOk()
            ->assertJsonPath('entry.state', 'deleted')
            ->assertJsonPath('entry.lines', []);
    }

    public function test_a_reply_brings_back_what_others_wrote_since_the_page_last_showed(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $id = $this->start($ana, $luis, 'Hola');
        app(PrivateMessagesInterface::class)->post($ana, $id, 'Mientras tanto');

        $this->actingAs($luis)
            ->postJson('/mensajes/'.$id->value, ['body' => 'Respuesta', 'despues' => 1])
            ->assertCreated()
            ->assertJsonPath('entry.number', 3)
            ->assertJsonPath('entries.0.number', 2)
            ->assertJsonPath('entries.0.lines.0.0.text', 'Mientras tanto')
            ->assertJsonPath('entries.1.number', 3);
    }

    public function test_message_pages_are_kept_encrypted_in_the_browser_history_and_signing_out_clears_it(): void
    {
        $ana = $this->person('Ana');
        $id = $this->start($ana, $this->person('Luis'), 'Hola');
        $this->actingAs($ana);

        foreach (['/mensajes', '/mensajes/nueva', '/mensajes/'.$id->value] as $url) {
            $this->get($url, ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])
                ->assertJsonPath('encryptHistory', true);
        }

        $this->post('/cerrar-sesion')->assertRedirect(route('home'));
        $this->get('/', ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])
            ->assertJsonPath('clearHistory', true);
    }

    public function test_an_empty_or_too_long_message_is_refused_on_the_server(): void
    {
        $ana = $this->person('Ana');
        $id = $this->start($ana, $this->person('Luis'), 'Hola');

        $this->actingAs($ana)->postJson('/mensajes/'.$id->value, ['body' => " \n "])->assertUnprocessable()->assertJsonValidationErrors('body');
        $this->postJson('/mensajes/'.$id->value, ['body' => str_repeat('a', MessagingRules::MAX_BODY_LENGTH + 1)])
            ->assertUnprocessable()
            ->assertJsonPath('errors.body.0', __('messaging.invalid.body_too_long', ['limit' => MessagingRules::MAX_BODY_LENGTH]));
    }

    public function test_the_people_search_answers_public_names_and_addresses_only(): void
    {
        $ana = $this->person('Ana');
        $martina = $this->person('Martina');

        $response = $this->actingAs($ana)->getJson('/mensajes/personas?q=mart')->assertOk();

        $response->assertExactJson(['people' => [[
            'name' => 'Martina',
            'avatarUrl' => null,
            'handle' => $this->handle($martina),
            'profileUrl' => '/miembros/'.$this->handle($martina),
            'erased' => false,
        ]]]);
    }

    public function test_the_new_conversation_page_takes_someone_chosen_only_when_they_can_be_written_to(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $hidden = $this->person('Oculta', ProfileVisibility::Hidden);

        $this->actingAs($ana)->get('/mensajes/nueva?para='.$this->handle($luis))
            ->assertInertia(fn (Assert $page) => $page->component('Messaging/Create')->where('preselected.name', 'Luis')->where('refusal', null));
        $this->get('/mensajes/nueva?para='.$this->handle($hidden))
            ->assertInertia(fn (Assert $page) => $page->where('preselected', null));

        app(MessagingSettingsServiceInterface::class)->save(MessagingOpenTo::Off);
        $this->get('/mensajes/nueva?para='.$this->handle($luis))
            ->assertInertia(fn (Assert $page) => $page->where('refusal', 'off')->where('preselected', null));
    }

    public function test_nothing_of_private_messages_is_seen_while_impersonating(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $id = $this->start($ana, $luis, 'Hola');
        $admin = UserModel::factory()->admin()->create(['display_name' => 'Admin']);

        $this->actingAs($admin);
        $this->app->make(ImpersonationServiceInterface::class)->start($admin, $luis, ImpersonationMode::Simulate);

        $this->get('/mensajes')
            ->assertForbidden()
            ->assertInertia(fn (Assert $page) => $page->component('Messaging/Unavailable')->where('messaging', null));
        $this->get('/mensajes/'.$id->value)->assertForbidden();
        $this->getJson('/mensajes/contador')->assertForbidden()->assertJson(['error' => 'impersonating']);
        $this->getJson('/mensajes/'.$id->value.'/entradas')->assertForbidden()->assertJson(['error' => 'impersonating']);
        $this->postJson('/mensajes/'.$id->value, ['body' => 'Como Luis'])->assertForbidden();

        $this->get('/')->assertInertia(fn (Assert $page) => $page->where('messaging', null));
    }

    public function test_the_envelope_is_hidden_while_the_site_keeps_free_conversations_off_and_one_reads_none(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $eva = $this->person('Eva');
        $this->start($ana, $luis, 'Hola');

        app(MessagingSettingsServiceInterface::class)->save(MessagingOpenTo::Off);

        $this->actingAs($eva)->get('/')->assertInertia(fn (Assert $page) => $page->where('messaging', null));
        $this->actingAs($luis)->get('/')->assertInertia(fn (Assert $page) => $page->where('messaging.unread', 1));

        app(MessagingSettingsServiceInterface::class)->save(MessagingOpenTo::PublicNames);
        $this->actingAs($eva)->get('/')->assertInertia(fn (Assert $page) => $page->where('messaging.unread', 0));
    }

    public function test_messages_have_a_limit_per_account_and_minute(): void
    {
        $ana = $this->person('Ana');
        $id = $this->start($ana, $this->person('Luis'), 'Hola');
        $this->actingAs($ana);

        foreach (range(1, MessagingRules::MESSAGES_PER_MINUTE) as $n) {
            $this->postJson('/mensajes/'.$id->value, ['body' => 'Mensaje '.$n])->assertCreated();
        }

        $this->postJson('/mensajes/'.$id->value, ['body' => 'Uno de más'])->assertTooManyRequests();
    }

    public function test_leaving_goes_back_to_the_inbox(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $id = $this->start($ana, $luis, 'Hola');

        $this->actingAs($ana)->post('/mensajes/'.$id->value.'/salir')->assertRedirect('/mensajes');
        $this->assertSame(1, DB::table('messaging_participants')->count());
    }

    public function test_muting_from_the_thread_is_the_mail_footers_mute(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $id = $this->start($ana, $luis, 'Hola');

        $this->actingAs($luis)->from('/mensajes/'.$id->value)
            ->post('/mensajes/'.$id->value.'/silenciar')
            ->assertRedirect('/mensajes/'.$id->value);
        $this->assertSame(1, DB::table('user_mail_subject_mutes')->where('subject_type', 'core.conversation')->where('subject_id', $id->value)->count());
        $this->get('/mensajes/'.$id->value)->assertInertia(fn (Assert $page) => $page->where('muted', true));

        $this->from('/mensajes/'.$id->value)->delete('/mensajes/'.$id->value.'/silenciar')->assertRedirect('/mensajes/'.$id->value);
        $this->assertSame(0, DB::table('user_mail_subject_mutes')->count());
    }

    private function start(UserModel $from, UserModel $to, string $body): ConversationId
    {
        return app(PrivateMessagesInterface::class)->start($from, null, [$this->handle($to)], $body);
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
