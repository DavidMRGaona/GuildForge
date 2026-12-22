<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\Messaging;

use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Messaging\Services\ConversationReaderInterface;
use App\Application\Messaging\Services\MessagingPeopleInterface;
use App\Application\Messaging\Services\MessagingSettingsServiceInterface;
use App\Application\Messaging\Services\PersonalMessagingInterface;
use App\Application\Messaging\Services\PrivateMessagesInterface;
use App\Application\Messaging\Services\UserBlocksInterface;
use App\Application\Services\UserServiceInterface;
use App\Domain\Messaging\Enums\MessagingOpenTo;
use App\Domain\Messaging\Enums\WhoCanWrite;
use App\Domain\Messaging\Exceptions\ConversationNotFoundException;
use App\Domain\Messaging\Exceptions\ConversationRefusedException;
use App\Domain\Profiles\ProfileVisibility;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserProfileModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Blocks and «Quién puede escribirme» (core#903): one-way and silent, only in free conversations,
 * and never said who blocked whom.
 */
final class BlocksAndPreferenceTest extends TestCase
{
    use LazilyRefreshDatabase;

    private PrivateMessagesInterface $messages;

    private PersonalMessagingInterface $personal;

    protected function setUp(): void
    {
        parent::setUp();

        app(MessagingSettingsServiceInterface::class)->save(MessagingOpenTo::PublicNames);
        $this->messages = app(PrivateMessagesInterface::class);
        $this->personal = app(PersonalMessagingInterface::class);
    }

    public function test_a_block_keeps_the_blocked_person_from_opening_adding_or_writing_and_says_it_like_any_refusal(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $eva = $this->person('Eva');
        $shared = $this->messages->start($luis, null, [$this->handle($ana)], 'Hola');
        $group = $this->messages->start($eva, null, [$this->handle($luis)], 'Grupo');

        $this->personal->blockByHandle($ana, $this->handle($luis));

        $this->assertRefused(ConversationRefusedException::UNAVAILABLE_PEOPLE, fn () => $this->messages->start($luis, null, [$this->handle($ana)], 'Otra'));
        $this->assertRefused(ConversationRefusedException::UNAVAILABLE_PEOPLE, fn () => $this->messages->addPeople($luis, $group, [$this->handle($ana)]));
        $this->assertRefused(ConversationRefusedException::CANNOT_WRITE, fn () => $this->messages->post($luis, $shared, 'Sigo'));
        $this->assertSame([], app(MessagingPeopleInterface::class)->search($luis, 'ana'));

        // The conversation stays, and whoever blocked still reads and writes in it
        $this->assertSame(2, $this->messages->post($ana, $shared, 'Adiós')->number);
        $this->assertCount(2, app(ConversationReaderInterface::class)->thread($luis, $shared)->entries);
    }

    public function test_a_block_is_one_way(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $this->personal->blockByHandle($ana, $this->handle($luis));

        $this->messages->start($ana, null, [$this->handle($luis)], 'Te escribo yo');

        $this->assertSame(1, DB::table('messaging_conversations')->count());
    }

    public function test_whom_one_writes_to_follows_each_persons_preference(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $preferences = $this->personal;

        $preferences->savePreference($luis, WhoCanWrite::Nobody);
        $this->assertRefused(ConversationRefusedException::UNAVAILABLE_PEOPLE, fn () => $this->messages->start($ana, null, [$this->handle($luis)], 'Hola'));

        $preferences->savePreference($luis, WhoCanWrite::AssociationMembers);
        $this->assertRefused(ConversationRefusedException::UNAVAILABLE_PEOPLE, fn () => $this->messages->start($ana, null, [$this->handle($luis)], 'Hola'));

        app(AuthorizationServiceInterface::class)->assignRole($ana, 'socio');
        $id = $this->messages->start($ana, null, [$this->handle($luis)], 'Hola');

        // Conversations that exist go on
        $preferences->savePreference($luis, WhoCanWrite::Nobody);
        $this->assertSame(2, $this->messages->post($ana, $id, 'Sigo')->number);
    }

    public function test_the_module_contract_answers_blocks_in_batches(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $eva = $this->person('Eva');
        $blocks = app(UserBlocksInterface::class);

        $blocks->block((string) $ana->id, strtoupper((string) $luis->id));
        $blocks->block((string) $ana->id, (string) $ana->id);
        $blocks->block((string) $ana->id, '0193b3c2-7a5e-7d11-9c2f-3a4b5c6d7e8f');
        $blocks->block((string) $eva->id, (string) $luis->id);

        $this->assertSame([(string) $luis->id], $blocks->blockedBy((string) $ana->id));
        $this->assertSame([(string) $luis->id], $blocks->blockedAmong((string) $ana->id, [(string) $luis->id, (string) $eva->id]));
        $this->assertEqualsCanonicalizing([(string) $ana->id, (string) $eva->id], $blocks->allBlockersOf((string) $luis->id));
        $this->assertSame([(string) $eva->id], $blocks->blockersOf((string) $luis->id, [(string) $eva->id]));

        $blocks->unblock((string) $ana->id, (string) $luis->id);
        $this->assertSame([], $blocks->blockedBy((string) $ana->id));
    }

    public function test_nobody_blocks_or_learns_blocks_while_impersonating(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        app(UserBlocksInterface::class)->block((string) $ana->id, (string) $luis->id);
        $this->mock(ImpersonationContextInterface::class, fn (MockInterface $mock) => $mock->shouldReceive('isActive')->andReturn(true));
        $blocks = app(UserBlocksInterface::class);

        $this->assertSame([], $blocks->blockedBy((string) $ana->id));
        $this->assertSame([], $blocks->blockedAmong((string) $ana->id, [(string) $luis->id]));
        $blocks->unblock((string) $ana->id, (string) $luis->id);
        $blocks->block((string) $luis->id, (string) $ana->id);
        $this->assertSame(1, DB::table('messaging_blocks')->count());
    }

    public function test_blocking_by_address_needs_a_profile_one_may_see(): void
    {
        $ana = $this->person('Ana');
        $hidden = $this->person('Oculta', ProfileVisibility::Hidden);

        $this->assertRefused(ConversationRefusedException::UNAVAILABLE_PEOPLE, fn () => $this->personal->blockByHandle($ana, $this->handle($hidden)));
        $this->assertRefused(ConversationRefusedException::UNAVAILABLE_PEOPLE, fn () => $this->personal->blockByHandle($ana, $this->handle($ana)));
        $this->assertRefused(ConversationRefusedException::UNAVAILABLE_PEOPLE, fn () => $this->personal->blockByHandle($ana, 'nadie-nunca'));
        $this->assertSame(0, DB::table('messaging_blocks')->count());
    }

    public function test_the_other_person_of_a_conversation_between_two_is_blocked_from_it_whatever_their_profile(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $eva = $this->person('Eva');
        $pair = $this->messages->start($luis, null, [$this->handle($ana)], 'Hola');
        $group = $this->messages->start($luis, null, [$this->handle($ana), $this->handle($eva)], 'Grupo');
        UserProfileModel::query()->whereKey($luis->id)->update(['visibility' => ProfileVisibility::Hidden->value]);

        $this->personal->blockInConversation($ana, $pair);
        $this->assertSame([(string) $luis->id], app(UserBlocksInterface::class)->blockedBy((string) $ana->id));

        $this->assertRefused(ConversationRefusedException::NOT_FREE, fn () => $this->personal->blockInConversation($ana, $group));
        $this->expectException(ConversationNotFoundException::class);
        $this->personal->blockInConversation($this->person('Fuera'), $pair);
    }

    public function test_the_list_unblocks_by_an_opaque_key_and_never_names_the_account(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $this->personal->blockByHandle($ana, $this->handle($luis));

        $settings = $this->personal->settingsFor($ana);
        $this->assertSame('anyone', $settings->whoCanWrite);
        $this->assertSame('public_names', $settings->siteOpenTo);
        $this->assertSame('Luis', $settings->blocked[0]->name);
        $this->assertStringNotContainsString((string) $luis->id, json_encode($settings->toArray(), JSON_THROW_ON_ERROR));

        $this->personal->unblock($ana, 'not-a-key');
        $this->personal->unblock($ana, $settings->blocked[0]->key);
        $this->assertSame([], $this->personal->settingsFor($ana)->blocked);

        $this->personal->blockByHandle($ana, $this->handle($luis));
        $this->personal->unblock($ana, $this->handle($luis));
        $this->assertSame(0, DB::table('messaging_blocks')->count());
    }

    public function test_anonymizing_takes_blocks_made_and_received_and_the_preference(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $this->personal->blockByHandle($ana, $this->handle($luis));
        $this->personal->blockByHandle($luis, $this->handle($ana));
        $this->personal->savePreference($ana, WhoCanWrite::Nobody);

        app(UserServiceInterface::class)->anonymize((string) $ana->id);

        $this->assertSame(0, DB::table('messaging_blocks')->count());
        $this->assertSame(0, DB::table('messaging_preferences')->count());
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
