<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\Messaging;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Mail\Services\MailCategoryRegistryInterface;
use App\Application\Mail\Services\MailSubjectMuteServiceInterface;
use App\Application\Messaging\Services\ConversationNoticesInterface;
use App\Application\Messaging\Services\MessagingSettingsServiceInterface;
use App\Application\Messaging\Services\PrivateMessagesInterface;
use App\Domain\Messaging\Enums\MessagingOpenTo;
use App\Domain\Messaging\Exceptions\ConversationNotFoundException;
use App\Domain\Messaging\ValueObjects\ConversationId;
use App\Domain\Profiles\ProfileVisibility;
use App\Infrastructure\Mail\Preferences\CoreMailCategories;
use App\Infrastructure\Messaging\Jobs\NotifyConversationEntryJob;
use App\Infrastructure\Messaging\Services\MessagingReads;
use App\Infrastructure\Persistence\Eloquent\Models\SiteNotificationModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserProfileModel;
use App\Notifications\Messaging\ConversationAddedNotification;
use App\Notifications\Messaging\ConversationMessageNotification;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Mockery;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * Private message notices (core#904): one per conversation until it is read, never with the text,
 * private in the bell, and muted per conversation.
 */
final class MessageNoticesTest extends TestCase
{
    use LazilyRefreshDatabase;

    private PrivateMessagesInterface $messages;

    protected function setUp(): void
    {
        parent::setUp();

        app(MessagingSettingsServiceInterface::class)->save(MessagingOpenTo::PublicNames);
        $this->messages = app(PrivateMessagesInterface::class);
    }

    public function test_the_category_is_optional_by_mail_and_in_the_bell_with_push_suggested(): void
    {
        $category = app(MailCategoryRegistryInterface::class)->find(CoreMailCategories::MESSAGES);

        $this->assertNotNull($category);
        $this->assertNull($category->mandatoryReason);
        $this->assertTrue($category->site);
        $this->assertTrue($category->mail);
        $this->assertTrue($category->pushSuggested);
        $this->assertFalse($category->digestible);
    }

    public function test_several_messages_in_a_row_notify_once_until_the_conversation_is_read(): void
    {
        Notification::fake();
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');

        $id = $this->messages->start($ana, null, [$this->handle($luis)], 'Hola');
        $this->messages->post($ana, $id, '¿Estás?');
        $this->messages->post($ana, $id, '¿Hola?');

        Notification::assertSentToTimes($luis, ConversationMessageNotification::class, 1);
        Notification::assertNotSentTo($ana, ConversationMessageNotification::class);

        // Reading re-arms it
        $this->messages->markRead($luis, $id, 3);
        $this->messages->post($ana, $id, 'Ya estoy');

        Notification::assertSentToTimes($luis, ConversationMessageNotification::class, 2);
    }

    public function test_the_author_is_never_told_and_every_other_reader_is(): void
    {
        Notification::fake();
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $eva = $this->person('Eva');

        $id = $this->messages->start($ana, 'Partida', [$this->handle($luis), $this->handle($eva)], 'Hola');
        $this->messages->post($luis, $id, 'Buenas');

        Notification::assertSentToTimes($eva, ConversationMessageNotification::class, 1);
        Notification::assertSentToTimes($luis, ConversationMessageNotification::class, 1);
        // Ana had not read Luis's message yet: told once
        Notification::assertSentToTimes($ana, ConversationMessageNotification::class, 1);
    }

    public function test_the_claim_is_won_once_and_never_for_what_was_read_already(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        Notification::fake();
        $id = $this->messages->start($ana, null, [$this->handle($luis)], 'Hola');
        $reads = app(MessagingReads::class);

        // The job already claimed message 1 for Luis
        $this->assertFalse($reads->claimNotice($id->value, (string) $luis->id, 1));
        $this->assertFalse($reads->claimNotice($id->value, (string) $luis->id, 2));

        $this->messages->markRead($luis, $id, 1);
        $this->assertFalse($reads->claimNotice($id->value, (string) $luis->id, 1));
        $this->assertTrue($reads->claimNotice($id->value, (string) $luis->id, 2));
        $this->assertFalse($reads->claimNotice($id->value, (string) $luis->id, 2));
    }

    public function test_a_message_deleted_before_the_job_runs_tells_nobody(): void
    {
        Notification::fake();
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $id = $this->messages->start($ana, null, [$this->handle($luis)], 'Hola');
        $this->messages->markRead($luis, $id, 1);
        $entry = $this->messages->post($ana, $id, 'Me equivoqué');
        Notification::assertSentToTimes($luis, ConversationMessageNotification::class, 2);

        $this->messages->deleteMessage($ana, $entry->id);
        $this->messages->markRead($luis, $id, 2);
        app()->call([new NotifyConversationEntryJob($id->value, 2, (string) $ana->id), 'handle']);

        Notification::assertSentToTimes($luis, ConversationMessageNotification::class, 2);
    }

    public function test_adding_people_tells_each_of_them(): void
    {
        Notification::fake();
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $eva = $this->person('Eva');
        $id = $this->messages->start($ana, 'Partida', [$this->handle($luis)], 'Hola');

        $this->messages->addPeople($luis, $id, [$this->handle($eva)]);

        Notification::assertSentTo($eva, ConversationAddedNotification::class, static fn (ConversationAddedNotification $notice): bool => $notice->conversationId === $id->value && $notice->actorId === (string) $luis->id);
        Notification::assertNotSentTo($ana, ConversationAddedNotification::class);
    }

    public function test_the_notice_never_carries_the_text_and_says_who_wrote_and_where(): void
    {
        $ana = $this->person('Ana *bold*');
        $luis = $this->person('Luis');
        Notification::fake();
        $id = $this->messages->start($ana, 'La [tumba]', [$this->handle($luis)], 'El secreto de la partida');

        $notice = new ConversationMessageNotification($id->value, 1, (string) $ana->id);

        $this->assertTrue($notice->shouldSend($luis, 'mail'));
        $mail = $notice->toMail($luis);
        $rendered = implode("\n", [$mail->subject, ...$mail->introLines, ...$mail->outroLines]);
        $this->assertStringNotContainsString('secreto', $rendered);
        $this->assertSame('Ana *bold* ha escrito en "La [tumba]"', $mail->subject);
        $this->assertStringContainsString('Ana \*bold\* ha escrito en "La \[tumba\]"', $rendered);
        $this->assertStringContainsString('Por privacidad, el mensaje no va en este correo.', $rendered);
        $this->assertSame(url('/mensajes/'.$id->value), $mail->actionUrl);
        // The plain text part shows the names as written, without backslashes (core#1014)
        $text = (string) $this->app->make(Markdown::class)->renderText((string) $mail->markdown, $mail->data());
        $this->assertStringContainsString('Ana *bold* ha escrito en "La [tumba]"', $text);
        $this->assertStringNotContainsString('<em', (string) $mail->render());

        $site = $notice->toSiteNotification($luis);
        $this->assertSame('Ana *bold* ha escrito en "La [tumba]"', $site->title);
        $this->assertNull($site->body);
        $this->assertTrue($site->private);
        $this->assertSame('/mensajes/'.$id->value, $site->url);
        $this->assertSame('core.conversation:'.$id->value, $site->groupKey);
        $this->assertSame((string) $ana->id, $site->actorId);

        $subject = $notice->mailSubject();
        $this->assertSame('core.conversation', $subject->type);
        $this->assertSame($id->value, $subject->id);
        $this->assertSame('La [tumba]', $subject->label);
    }

    public function test_without_a_title_the_notice_and_the_subject_use_names_only(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        Notification::fake();
        $id = $this->messages->start($ana, null, [$this->handle($luis)], 'Hola');

        $notice = new ConversationMessageNotification($id->value, 1, (string) $ana->id);
        $this->assertSame('Ana te ha escrito', $notice->toSiteNotification($luis)->title);
        $this->assertSame('Conversación con Ana, Luis', $notice->mailSubject()->label);

        $added = new ConversationAddedNotification($id->value, (string) $ana->id);
        $this->assertSame('Ana te ha añadido a una conversación', $added->toSiteNotification($luis)->title);
    }

    public function test_a_name_of_no_break_spaces_is_in_neither_the_subject_nor_the_signature(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        Notification::fake();
        $id = $this->messages->start($ana, null, [$this->handle($luis)], 'Hola');
        $ana->forceFill(['display_name' => "\u{00A0}"])->save();

        $notice = new ConversationMessageNotification($id->value, 1, (string) $ana->id);

        $this->assertSame('Conversación con Luis', $notice->mailSubject()->label);
        $this->assertSame(__('messaging.notices.wrote', ['name' => __('messaging.notices.someone')]), $notice->toSiteNotification($luis)->title);
    }

    public function test_being_added_shows_the_names_and_the_title_as_written_in_the_mail(): void
    {
        $ana = $this->person('Ana *bold*');
        $luis = $this->person('Luis');
        Notification::fake();
        $id = $this->messages->start($ana, 'La [tumba] de _Sal_', [$this->handle($luis)], 'Hola');

        $mail = (new ConversationAddedNotification($id->value, (string) $ana->id))->toMail($luis);
        $text = (string) $this->app->make(Markdown::class)->renderText((string) $mail->markdown, $mail->data());
        $html = (string) $mail->render();

        $this->assertSame('Ana *bold* te ha añadido a "La [tumba] de _Sal_"', $mail->subject);
        $this->assertStringContainsString('Ana *bold* te ha añadido a "La [tumba] de _Sal_"', $text);
        $this->assertStringNotContainsString('\\', $text);
        $this->assertDoesNotMatchRegularExpression('/<(em|strong)\b/', $html);
        $this->assertStringContainsString('Ana *bold* te ha añadido a "La [tumba] de _Sal_"', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5));
    }

    public function test_it_is_dropped_once_read_left_or_while_impersonating(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $eva = $this->person('Eva');
        Notification::fake();
        $id = $this->messages->start($ana, null, [$this->handle($luis), $this->handle($eva)], 'Hola');
        $notice = new ConversationMessageNotification($id->value, 1, (string) $ana->id);

        $this->assertTrue($notice->shouldSend($eva, 'mail'));

        $this->messages->markRead($eva, $id, 1);
        $this->assertFalse($notice->shouldSend($eva, 'mail'));

        $this->messages->leave($luis, $id);
        $this->assertFalse((new ConversationMessageNotification($id->value, 1, (string) $ana->id))->shouldSend($luis, 'mail'));

        $impersonation = Mockery::mock(ImpersonationContextInterface::class);
        $impersonation->allows('isActive')->andReturnTrue();
        $this->app->instance(ImpersonationContextInterface::class, $impersonation);
        $this->assertFalse((new ConversationAddedNotification($id->value, (string) $ana->id))->shouldSend($eva, 'mail'));
    }

    public function test_the_bell_row_is_private_and_reading_the_conversation_reads_it_for_that_person_only(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $eva = $this->person('Eva');

        $id = $this->messages->start($ana, null, [$this->handle($luis), $this->handle($eva)], 'Hola');

        $rows = SiteNotificationModel::query()->where('subject_id', $id->value)->get();
        $this->assertCount(2, $rows);
        $this->assertTrue($rows->every(static fn (SiteNotificationModel $row): bool => $row->is_private && $row->body === null && $row->read_at === null));

        $this->messages->markRead($luis, $id, 1);

        $this->assertNotNull($this->bellRow($id, $luis)->read_at);
        $this->assertNull($this->bellRow($id, $eva)->read_at);

        // Leaving reads them too
        $this->messages->leave($eva, $id);
        $this->assertNotNull($this->bellRow($id, $eva)->read_at);
    }

    public function test_the_last_one_out_takes_its_notices_and_mutes_away(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $id = $this->messages->start($ana, null, [$this->handle($luis)], 'Hola');
        app(ConversationNoticesInterface::class)->mute($luis, $id);

        $this->messages->leave($ana, $id);
        $this->messages->leave($luis, $id);

        $this->assertSame(0, SiteNotificationModel::query()->where('subject_id', $id->value)->count());
        $this->assertSame([], app(MailSubjectMuteServiceInterface::class)->mutedFor($luis));
    }

    public function test_only_a_reader_mutes_a_conversation_and_a_muted_one_leaves_the_bell_quiet(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $outsider = $this->person('Fuera');
        $id = $this->messages->start($ana, null, [$this->handle($luis)], 'Hola');
        $notices = app(ConversationNoticesInterface::class);

        $this->assertTrue($notices->canMute($luis, $id));
        $this->assertFalse($notices->isMuted($luis, $id));
        $notices->mute($luis, $id);
        $this->assertTrue($notices->isMuted($luis, $id));

        $this->messages->markRead($luis, $id, 1);
        $this->messages->post($ana, $id, 'Otra cosa');
        $this->assertSame(1, SiteNotificationModel::query()->where('subject_id', $id->value)->where('user_id', $luis->id)->count());
        $this->assertNotNull($this->bellRow($id, $luis)->read_at);

        $notices->unmute($luis, $id);
        $this->assertFalse($notices->isMuted($luis, $id));

        $this->assertFalse($notices->canMute($outsider, $id));
        $this->expectException(ConversationNotFoundException::class);
        $notices->mute($outsider, $id);
    }

    public function test_while_impersonating_the_muted_list_names_no_conversation(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $id = $this->messages->start($ana, 'Partida secreta', [$this->handle($luis)], 'Hola');
        app(ConversationNoticesInterface::class)->mute($luis, $id);
        $this->assertCount(1, app(MailSubjectMuteServiceInterface::class)->mutedFor($luis));

        $impersonation = Mockery::mock(ImpersonationContextInterface::class);
        $impersonation->allows('isActive')->andReturnTrue();
        $this->app->instance(ImpersonationContextInterface::class, $impersonation);

        $this->assertSame([], app(MailSubjectMuteServiceInterface::class)->mutedFor($luis));
    }

    public function test_replying_having_read_everything_reads_the_writers_own_notices(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $id = $this->messages->start($ana, null, [$this->handle($luis)], 'Hola');
        $this->messages->post($luis, $id, 'Buenas');
        $this->assertNull($this->bellRow($id, $ana)->read_at);

        // Ana answers from the inbox without opening the thread first: nothing was read
        $this->messages->post($ana, $id, 'Sin leer');
        $this->assertNull($this->bellRow($id, $ana)->read_at);

        $this->messages->markRead($ana, $id, 3);
        $this->messages->post($luis, $id, 'Otra');
        $this->messages->markRead($ana, $id, 3);
        $this->messages->post($ana, $id, 'Leído todo');
        $this->assertSame(0, SiteNotificationModel::query()->where('user_id', $ana->id)->whereNull('read_at')->count());
    }

    #[TestWith([null])]
    #[TestWith(["\u{00A0}"])]
    public function test_an_author_without_a_public_name_takes_nobodys_claim(?string $blank): void
    {
        Notification::fake();
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $id = $this->messages->start($ana, null, [$this->handle($luis)], 'Hola');
        $this->messages->markRead($luis, $id, 1);

        Queue::fake();
        $this->messages->post($ana, $id, 'Otra');
        $ana->forceFill(['display_name' => $blank])->save();
        app()->call([new NotifyConversationEntryJob($id->value, 2, (string) $ana->id), 'handle']);

        Notification::assertSentToTimes($luis, ConversationMessageNotification::class, 1);
        // The claim is still there for a notice that can be sent
        $this->assertTrue(app(MessagingReads::class)->claimNotice($id->value, (string) $luis->id, 2));
    }

    private function bellRow(ConversationId $id, UserModel $user): SiteNotificationModel
    {
        return SiteNotificationModel::query()->where('subject_id', $id->value)->where('user_id', $user->id)->sole();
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
