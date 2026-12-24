<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\Messaging;

use App\Application\Mail\DTOs\MailCategoryDTO;
use App\Application\Mail\DTOs\MailSubjectDTO;
use App\Application\Mail\Services\MailCategoryRegistryInterface;
use App\Application\Mail\Services\MailSubjectMuteServiceInterface;
use App\Application\Messaging\Contracts\ConversationContextInterface;
use App\Application\Messaging\DTOs\ConversationContextDTO;
use App\Application\Messaging\Services\ConversationAccessInterface;
use App\Application\Messaging\Services\ConversationContextRegistryInterface;
use App\Application\Messaging\Services\ConversationPartyRegistryInterface;
use App\Application\Messaging\Services\ConversationReaderInterface;
use App\Application\Messaging\Services\ConversationServiceInterface;
use App\Application\Messaging\Services\PrivateMessagesInterface;
use App\Domain\Messaging\Enums\EntryKind;
use App\Domain\Messaging\Exceptions\ConversationNotFoundException;
use App\Domain\Messaging\Exceptions\ConversationRefusedException;
use App\Domain\Messaging\Exceptions\InvalidMessageException;
use App\Domain\Messaging\ValueObjects\ConversationId;
use App\Domain\Messaging\ValueObjects\ParticipantRef;
use App\Infrastructure\Messaging\Services\MessagingRestrictions;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingConversationModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingEntryModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Notifications\Messaging\ConversationMessageNotification;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\Notification;
use Tests\Support\Messaging\FakeConversationContext;
use Tests\Support\Messaging\FakeConversationParty;
use Tests\TestCase;

/**
 * Conversations about a module's thing (core#905): opened by the first message with the thing's
 * participants, a party that signs as one with live membership, closing, and failing closed when
 * the module is gone.
 */
final class ContextConversationsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private FakeConversationContext $context;

    private FakeConversationParty $party;

    private PrivateMessagesInterface $messages;

    private UserModel $ana;

    private UserModel $director;

    private UserModel $codirector;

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

        $this->messages = app(PrivateMessagesInterface::class);
        $this->ana = UserModel::factory()->create(['display_name' => 'Ana']);
        $this->director = UserModel::factory()->create(['display_name' => 'Luis']);
        $this->codirector = UserModel::factory()->create(['display_name' => 'Eva']);

        $this->party->members['c1'] = [(string) $this->director->id, (string) $this->codirector->id];
        $this->party->labels['c1'] = 'La dirección de la campaña';
        $this->context->participants['r1'] = [ParticipantRef::account((string) $this->ana->id), ParticipantRef::party('example.direction', 'c1')];
        $this->context->titles['r1'] = 'Solicitud a "La tumba"';
    }

    public function test_the_first_message_opens_the_conversation_with_the_things_participants(): void
    {
        $this->assertSame(0, MessagingConversationModel::query()->count());

        $entry = $this->messages->postInContext($this->ana, 'example.request', 'r1', 'Hola, quiero unirme');

        $this->assertSame(1, $entry->number);
        $row = MessagingConversationModel::query()->sole();
        $this->assertSame('example.request', $row->context_type);
        $this->assertSame('r1', $row->context_id);

        // The second one goes to the same conversation
        $this->messages->postInContext($this->director, 'example.request', 'r1', 'Bienvenida');
        $this->assertSame(1, MessagingConversationModel::query()->count());
    }

    public function test_a_refused_first_message_leaves_no_conversation_behind(): void
    {
        try {
            $this->messages->postInContext($this->ana, 'example.request', 'r1', '   ');
            $this->fail('A blank message was taken.');
        } catch (InvalidMessageException) {
            $this->assertSame(0, MessagingConversationModel::query()->count());
        }

        $this->context->open['r1'] = false;
        $this->assertRefused(ConversationRefusedException::CLOSED, fn () => $this->messages->postInContext($this->ana, 'example.request', 'r1', 'Hola'));
        $this->assertSame(0, MessagingConversationModel::query()->count());
    }

    /**
     * The muted list asks for many conversations at once (core#1228): who reads each is still decided
     * by the rule of the thread, parties included.
     */
    public function test_the_muted_list_names_it_only_to_whoever_reads_it_now(): void
    {
        $this->messages->postInContext($this->ana, 'example.request', 'r1', 'Hola');
        $id = (string) MessagingConversationModel::query()->value('id');
        $stranger = UserModel::factory()->create(['display_name' => 'Fuera']);
        $mutes = app(MailSubjectMuteServiceInterface::class);

        foreach ([$this->ana, $this->director, $stranger] as $person) {
            $mutes->mute($person, new MailSubjectDTO('core.conversation', $id, 'Antiguo'));
        }

        $this->assertSame($this->context->label(), $mutes->mutedFor($this->ana)[0]->label);
        $this->assertSame($this->context->label(), $mutes->mutedFor($this->director)[0]->label);
        $this->assertNull($mutes->mutedFor($stranger)[0]->label);
    }

    public function test_an_unknown_thing_answers_like_one_the_person_takes_no_part_in(): void
    {
        $this->expectException(ConversationNotFoundException::class);
        $this->messages->postInContext($this->ana, 'example.request', 'nope', 'Hola');
    }

    public function test_somebody_the_thing_does_not_count_never_opens_or_reads_it(): void
    {
        $stranger = UserModel::factory()->create(['display_name' => 'Fuera']);

        try {
            $this->messages->postInContext($stranger, 'example.request', 'r1', 'Hola');
            $this->fail('A stranger opened a conversation.');
        } catch (ConversationNotFoundException) {
            $this->assertSame(0, MessagingConversationModel::query()->count());
        }

        $this->messages->postInContext($this->ana, 'example.request', 'r1', 'Hola');
        $id = ConversationId::fromString((string) MessagingConversationModel::query()->value('id'));
        $this->assertFalse(app(ConversationAccessInterface::class)->canRead((string) $stranger->id, $id));
    }

    public function test_a_party_signs_as_one_and_only_its_members_learn_who_wrote(): void
    {
        $this->messages->postInContext($this->ana, 'example.request', 'r1', 'Hola');
        $this->messages->postInContext($this->director, 'example.request', 'r1', 'Bienvenida');
        $id = ConversationId::fromString((string) MessagingConversationModel::query()->value('id'));
        $reader = app(ConversationReaderInterface::class);

        $forAna = $reader->thread($this->ana, $id)->entries[1];
        $this->assertSame('La dirección de la campaña', $forAna->author?->name);
        $this->assertNull($forAna->author->handle);
        $this->assertNull($forAna->writtenBy);
        $this->assertStringNotContainsString('Luis', (string) json_encode($reader->thread($this->ana, $id)->entries));

        $forEva = $reader->thread($this->codirector, $id)->entries[1];
        $this->assertSame('La dirección de la campaña', $forEva->author?->name);
        $this->assertSame('Luis', $forEva->writtenBy?->name);

        $forLuis = $reader->thread($this->director, $id)->entries[1];
        $this->assertTrue($forLuis->mine);
        $this->assertSame('La dirección de la campaña', $forLuis->party);

        $thread = $reader->thread($this->ana, $id);
        $this->assertSame('Solicitud a "La tumba"', $thread->title);
        $this->assertSame('Solicitud de prueba', $thread->contextLabel);
        $this->assertSame('/solicitudes/r1', $thread->contextUrl);
        $this->assertSame(['La dirección de la campaña'], array_map(static fn ($person): string => $person->name, $thread->others));
        $this->assertFalse($thread->canManagePeople);
    }

    public function test_somebody_whose_messages_were_withdrawn_writes_in_no_context_either(): void
    {
        $this->messages->postInContext($this->ana, 'example.request', 'r1', 'Hola');
        app(MessagingRestrictions::class)->restrict((string) $this->director->id, 3, null, null);

        $this->assertRefused(ConversationRefusedException::BARRED, fn () => $this->messages->postInContext($this->director, 'example.request', 'r1', 'Respuesta'));
        // The rest of the party still answers
        $this->messages->postInContext($this->codirector, 'example.request', 'r1', 'Respuesta');
        $this->addToAssertionCount(1);
    }

    public function test_membership_is_read_at_each_moment(): void
    {
        $this->messages->postInContext($this->ana, 'example.request', 'r1', 'Hola');
        $id = ConversationId::fromString((string) MessagingConversationModel::query()->value('id'));
        $access = app(ConversationAccessInterface::class);
        $newcomer = UserModel::factory()->create(['display_name' => 'Nueva']);

        $this->assertFalse($access->canRead((string) $newcomer->id, $id));

        $this->party->members['c1'] = [(string) $this->director->id, (string) $newcomer->id];
        $this->refreshScopes();
        $access = app(ConversationAccessInterface::class);

        $this->assertTrue($access->canRead((string) $newcomer->id, $id));
        $this->assertFalse($access->canRead((string) $this->codirector->id, $id));
        $this->assertSame('Hola', implode('', array_column(app(ConversationReaderInterface::class)->thread($newcomer, $id)->entries[0]->lines[0], 'text')));
    }

    public function test_with_nobody_on_the_other_side_nobody_writes(): void
    {
        $this->party->members['c1'] = [];

        $this->assertRefused(ConversationRefusedException::NOBODY_TO_READ, fn () => $this->messages->postInContext($this->ana, 'example.request', 'r1', 'Hola'));
    }

    public function test_the_module_decides_when_it_takes_messages_and_closing_leaves_it_read_only(): void
    {
        $this->messages->postInContext($this->ana, 'example.request', 'r1', 'Hola');
        $id = ConversationId::fromString((string) MessagingConversationModel::query()->value('id'));

        $this->context->open['r1'] = false;
        $this->assertRefused(ConversationRefusedException::CLOSED, fn () => $this->messages->post($this->ana, $id, 'Otra'));

        $this->context->open['r1'] = true;
        app(ConversationServiceInterface::class)->close('example.request', 'r1', 'accepted');
        app(ConversationServiceInterface::class)->close('example.request', 'r1', 'accepted');

        $this->assertSame(1, MessagingEntryModel::query()->where('kind', EntryKind::Closed->value)->count());
        $thread = app(ConversationReaderInterface::class)->thread($this->ana, $id);
        $this->assertSame('La solicitud se aceptó', $thread->closedReason);
        $this->assertSame(ConversationRefusedException::CLOSED, $thread->write->refusal);
    }

    public function test_a_module_that_is_gone_leaves_the_conversation_read_only_and_unnamed(): void
    {
        $this->messages->postInContext($this->ana, 'example.request', 'r1', 'Hola');
        $id = ConversationId::fromString((string) MessagingConversationModel::query()->value('id'));

        $this->context->failing = true;
        $this->refreshScopes();

        $thread = app(ConversationReaderInterface::class)->thread($this->ana, $id);
        $this->assertSame('Conversación no disponible', $thread->title);
        $this->assertNull($thread->contextUrl);
        $this->assertFalse($thread->write->canWrite);
        $this->assertSame(ConversationRefusedException::UNAVAILABLE, $thread->write->refusal);
    }

    public function test_the_context_lowers_the_length_and_limits_the_messages(): void
    {
        $this->context->maxBodyLength = 10;
        $this->context->maxMessages = 2;

        $this->expectExceptionObject(InvalidMessageException::bodyTooLong(10));
        try {
            $this->messages->postInContext($this->ana, 'example.request', 'r1', str_repeat('a', 11));
        } finally {
            $this->messages->postInContext($this->ana, 'example.request', 'r1', 'Uno');
            $this->messages->postInContext($this->director, 'example.request', 'r1', 'Dos');
            $this->assertRefused(ConversationRefusedException::LIMIT, fn () => $this->messages->postInContext($this->ana, 'example.request', 'r1', 'Tres'));
        }
    }

    public function test_a_message_tells_the_other_side_with_its_category_and_mails_only_whom_the_party_says(): void
    {
        Notification::fake();
        $this->party->noticeRecipients['c1'] = [(string) $this->director->id];

        $this->messages->postInContext($this->ana, 'example.request', 'r1', 'Hola');

        Notification::assertSentTo($this->director, ConversationMessageNotification::class, static fn (ConversationMessageNotification $notice, array $channels): bool => $notice->mailCategory() === 'example.requests' && in_array('mail', $channels, true));
        Notification::assertSentTo($this->codirector, ConversationMessageNotification::class, static fn (ConversationMessageNotification $notice, array $channels): bool => ! in_array('mail', $channels, true));
        Notification::assertNotSentTo($this->ana, ConversationMessageNotification::class);

        // A director's answer tells Ana, never the other director, and never names who wrote
        $this->messages->markRead($this->ana, ConversationId::fromString((string) MessagingConversationModel::query()->value('id')), 1);
        $this->messages->postInContext($this->director, 'example.request', 'r1', 'Bienvenida');
        Notification::assertSentToTimes($this->codirector, ConversationMessageNotification::class, 1);
        Notification::assertSentTo($this->ana, ConversationMessageNotification::class, function (ConversationMessageNotification $notice): bool {
            $site = $notice->toSiteNotification($this->ana);

            return $site->actorId === null && $site->title === 'La dirección de la campaña te ha escrito: Solicitud a "La tumba"';
        });
    }

    public function test_the_party_signs_and_the_thing_is_named_as_written_in_the_mail(): void
    {
        Notification::fake();
        $this->party->labels['c1'] = 'La *dirección* [x](https://evil.test)';
        $this->context->titles['r1'] = 'Solicitud a _La tumba_';
        $this->messages->postInContext($this->ana, 'example.request', 'r1', 'Hola');
        $this->messages->postInContext($this->director, 'example.request', 'r1', 'Bienvenida');

        $mail = (new ConversationMessageNotification((string) MessagingConversationModel::query()->value('id'), 2, (string) $this->director->id))->toMail($this->ana);
        $text = (string) $this->app->make(Markdown::class)->renderText((string) $mail->markdown, $mail->data());
        $html = (string) $mail->render();
        $line = 'La *dirección* [x](https://evil.test) te ha escrito: Solicitud a _La tumba_';

        $this->assertSame($line, $mail->subject);
        $this->assertStringContainsString($line, $text);
        $this->assertStringNotContainsString('\\', $text);
        $this->assertStringNotContainsString('href="https://evil.test', $html);
        $this->assertDoesNotMatchRegularExpression('/<(em|strong)\b/', $html);
        $this->assertStringContainsString($line, html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5));
    }

    public function test_the_inbox_shows_a_partys_conversations_and_its_own_messages_never_count_as_unread(): void
    {
        $this->messages->postInContext($this->ana, 'example.request', 'r1', 'Hola');
        $reader = app(ConversationReaderInterface::class);

        $this->assertTrue($reader->readsAny($this->codirector));
        $this->assertSame(1, $reader->unreadCount($this->codirector));
        $row = $reader->inbox($this->codirector, 1, false)->rows[0];
        $this->assertSame('Solicitud a "La tumba"', $row->title);
        $this->assertSame('Solicitud de prueba', $row->contextLabel);
        $this->assertSame(['Ana'], $row->people);

        $id = ConversationId::fromString($row->id);
        $this->messages->markRead($this->codirector, $id, 1);
        $this->messages->postInContext($this->director, 'example.request', 'r1', 'Bienvenida');
        $this->assertSame(0, $reader->unreadCount($this->codirector));
        $this->assertSame(1, $reader->unreadCount($this->ana));
    }

    public function test_forgetting_the_thing_takes_its_conversation_away(): void
    {
        $this->messages->postInContext($this->ana, 'example.request', 'r1', 'Hola');

        app(ConversationServiceInterface::class)->forget('example.request', 'r1');

        $this->assertSame(0, MessagingConversationModel::query()->count());
        $this->assertSame(0, MessagingEntryModel::query()->count());
    }

    public function test_the_registry_leaves_out_types_of_other_modules_and_duplicates(): void
    {
        $registry = app(ConversationContextRegistryInterface::class);
        $this->app->instance(ForeignConversationContext::class, new ForeignConversationContext('other.request'));
        $registry->register(ForeignConversationContext::class, 'example');
        $this->assertNull($registry->classFor('other.request'));

        $this->app->instance(SecondConversationContext::class, new SecondConversationContext('example.request'));
        $registry->register(SecondConversationContext::class, 'example');
        $this->assertNull($registry->classFor('example.request'));
    }

    private function refreshScopes(): void
    {
        $this->app->forgetScopedInstances();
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

/** A context whose type is not its module's. */
final readonly class ForeignConversationContext implements ConversationContextInterface
{
    public function __construct(private string $type) {}

    public function type(): string
    {
        return $this->type;
    }

    public function label(): string
    {
        return 'X';
    }

    public function participants(string $contextId): array
    {
        return [];
    }

    public function isOpen(string $contextId): bool
    {
        return true;
    }

    public function describe(string $contextId, string $viewerId): ?ConversationContextDTO
    {
        return null;
    }

    public function mailCategory(ParticipantRef $recipient): string
    {
        return 'x';
    }

    public function maxBodyLength(): int
    {
        return 10;
    }

    public function maxMessages(): ?int
    {
        return null;
    }

    public function closedReasonLabel(string $reason): ?string
    {
        return null;
    }
}

/** A second class claiming a type already taken. */
final readonly class SecondConversationContext implements ConversationContextInterface
{
    public function __construct(private string $type) {}

    public function type(): string
    {
        return $this->type;
    }

    public function label(): string
    {
        return 'X';
    }

    public function participants(string $contextId): array
    {
        return [];
    }

    public function isOpen(string $contextId): bool
    {
        return true;
    }

    public function describe(string $contextId, string $viewerId): ?ConversationContextDTO
    {
        return null;
    }

    public function mailCategory(ParticipantRef $recipient): string
    {
        return 'x';
    }

    public function maxBodyLength(): int
    {
        return 10;
    }

    public function maxMessages(): ?int
    {
        return null;
    }

    public function closedReasonLabel(string $reason): ?string
    {
        return null;
    }
}
