<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging;

use App\Application\Impersonation\Services\ImpersonationServiceInterface;
use App\Application\Messaging\Services\MessagingPreferencesInterface;
use App\Application\Messaging\Services\MessagingSettingsServiceInterface;
use App\Application\Messaging\Services\PrivateMessagesInterface;
use App\Application\Messaging\Services\UserBlocksInterface;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Domain\Messaging\Enums\MessagingOpenTo;
use App\Domain\Messaging\Enums\WhoCanWrite;
use App\Domain\Profiles\ProfileVisibility;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserProfileModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The routes of blocks and «Quién puede escribirme» (core#903), and the «Mensajes» tab of `/perfil`.
 */
final class MessagingBlocksEndpointsTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(MessagingSettingsServiceInterface::class)->save(MessagingOpenTo::PublicNames);
    }

    public function test_blocking_and_unblocking_by_address_answer_json_callers_with_no_content(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $this->actingAs($ana);

        $this->postJson('/mensajes/bloqueos', ['handle' => $this->handle($luis)])->assertNoContent();
        $this->assertSame([(string) $luis->id], app(UserBlocksInterface::class)->blockedBy((string) $ana->id));

        $listed = $this->getJson('/mensajes/bloqueos')->assertOk()->assertJsonPath('blocked.0.name', 'Luis');
        $this->assertStringNotContainsString((string) $luis->id, (string) $listed->getContent());

        $this->deleteJson('/mensajes/bloqueos/'.$listed->json('blocked.0.key'))->assertNoContent();
        $this->assertSame([], app(UserBlocksInterface::class)->blockedBy((string) $ana->id));

        $this->postJson('/mensajes/bloqueos', ['handle' => $this->handle($luis)])->assertNoContent();
        $this->deleteJson('/mensajes/bloqueos/'.$this->handle($luis))->assertNoContent();
        $this->assertSame([], app(UserBlocksInterface::class)->blockedBy((string) $ana->id));
    }

    public function test_an_address_one_may_not_see_is_refused_like_an_unknown_one(): void
    {
        $ana = $this->person('Ana');
        $hidden = $this->person('Oculta', ProfileVisibility::Hidden);
        $this->actingAs($ana);

        $hiddenAnswer = $this->postJson('/mensajes/bloqueos', ['handle' => $this->handle($hidden)])->assertUnprocessable();
        $unknownAnswer = $this->postJson('/mensajes/bloqueos', ['handle' => 'nadie-nunca'])->assertUnprocessable();

        $this->assertSame($unknownAnswer->json('errors'), $hiddenAnswer->json('errors'));
    }

    public function test_the_thread_blocks_the_other_person_of_a_conversation_between_two(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $id = app(PrivateMessagesInterface::class)->start($luis, null, [$this->handle($ana)], 'Hola');
        $this->actingAs($ana)->get('/mensajes/'.$id->value)->assertInertia(fn (Assert $page) => $page->where('canBlock', true));

        $this->actingAs($ana)
            ->from('/mensajes/'.$id->value)
            ->post('/mensajes/'.$id->value.'/bloquear')
            ->assertRedirect('/mensajes/'.$id->value);

        $this->assertSame([(string) $luis->id], app(UserBlocksInterface::class)->blockedBy((string) $ana->id));
        $this->actingAs($ana)->get('/mensajes/'.$id->value)->assertInertia(fn (Assert $page) => $page->where('canBlock', false));
        $this->actingAs($luis)->get('/mensajes/'.$id->value)
            ->assertInertia(fn (Assert $page) => $page->where('thread.canWrite', false)->where('thread.refusal', __('messaging.refusals.cannot_write')));
    }

    public function test_the_preference_takes_only_its_three_values(): void
    {
        $ana = $this->person('Ana');
        $this->actingAs($ana);

        $this->from('/perfil?tab=mensajes')->put('/mensajes/preferencia', ['whoCanWrite' => 'nobody'])->assertRedirect('/perfil?tab=mensajes');
        $this->assertSame(WhoCanWrite::Nobody, app(MessagingPreferencesInterface::class)->whoCanWrite((string) $ana->id));

        $this->putJson('/mensajes/preferencia', ['whoCanWrite' => 'everyone'])->assertUnprocessable()->assertJsonValidationErrors('whoCanWrite');
    }

    public function test_the_profile_tab_shows_ones_own_choices_and_nothing_while_impersonating(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        app(UserBlocksInterface::class)->block((string) $ana->id, (string) $luis->id);

        $this->actingAs($ana)->get('/perfil')->assertInertia(fn (Assert $page) => $page
            ->where('messagingSettings.whoCanWrite', 'anyone')
            ->where('messagingSettings.siteOpenTo', 'public_names')
            ->where('messagingSettings.blocked.0.name', 'Luis'));

        $admin = UserModel::factory()->admin()->create();
        $this->actingAs($admin);
        app(ImpersonationServiceInterface::class)->start($admin, $ana, ImpersonationMode::Simulate);

        $this->get('/perfil')->assertInertia(fn (Assert $page) => $page->where('messagingSettings', null));
        $this->getJson('/mensajes/bloqueos')->assertForbidden()->assertJson(['error' => 'impersonating']);
        $this->postJson('/mensajes/bloqueos', ['handle' => $this->handle($luis)])->assertForbidden();
        $this->putJson('/mensajes/preferencia', ['whoCanWrite' => 'nobody'])->assertForbidden();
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
