<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\Messaging;

use App\Application\Messaging\Services\ConversationReaderInterface;
use App\Application\Messaging\Services\MessageModerationInterface;
use App\Application\Messaging\Services\MessageReportsInterface;
use App\Application\Messaging\Services\MessagingErasureInterface;
use App\Application\Messaging\Services\MessagingSettingsServiceInterface;
use App\Application\Messaging\Services\PrivateMessagesInterface;
use App\Domain\Messaging\Enums\MessagingOpenTo;
use App\Domain\Messaging\Enums\ReportReason;
use App\Domain\Messaging\Enums\ReportResolution;
use App\Domain\Messaging\Exceptions\ConversationNotFoundException;
use App\Domain\Messaging\Exceptions\ConversationRefusedException;
use App\Domain\Messaging\MessagingRules;
use App\Domain\Messaging\ValueObjects\ConversationId;
use App\Domain\Profiles\ProfileVisibility;
use App\Infrastructure\Mail\Preferences\CoreMailCategories;
use App\Infrastructure\Messaging\Services\MessagingRestrictions;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingEntryModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingReportModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingRestrictionModel;
use App\Infrastructure\Persistence\Eloquent\Models\SiteNotificationModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserProfileModel;
use App\Notifications\Messaging\MessageReportedNotification;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Tests\Support\Authorization\CreatesUsersWithPermissions;
use Tests\TestCase;

/**
 * Reporting a private message and what the moderation may do about it (core#906): a frozen copy of
 * the message and its surroundings, never the whole conversation; hide, dismiss, withdraw messages.
 */
final class MessageReportsTest extends TestCase
{
    use CreatesUsersWithPermissions;
    use LazilyRefreshDatabase;

    private PrivateMessagesInterface $messages;

    private MessageReportsInterface $reports;

    private MessageModerationInterface $moderation;

    protected function setUp(): void
    {
        parent::setUp();

        app(MessagingSettingsServiceInterface::class)->save(MessagingOpenTo::PublicNames);
        $this->messages = app(PrivateMessagesInterface::class);
        $this->reports = app(MessageReportsInterface::class);
        $this->moderation = app(MessageModerationInterface::class);
    }

    public function test_a_report_keeps_a_frozen_copy_of_the_message_and_three_entries_on_each_side(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $id = $this->messages->start($ana, null, [$this->handle($luis)], 'Uno');
        foreach (['Dos', 'Tres', 'Cuatro', 'Cinco'] as $body) {
            $this->messages->post($ana, $id, $body);
        }
        $reported = $this->messages->post($ana, $id, 'Seis, el malo');
        foreach (['Siete', 'Ocho', 'Nueve', 'Diez'] as $body) {
            $this->messages->post($luis, $id, $body);
        }

        $this->reports->report($luis, $reported->id, ReportReason::Offensive, '  Me insulta  ');

        $report = MessagingReportModel::query()->sole();
        $this->assertSame($reported->id, $report->message_id);
        $this->assertSame((string) $ana->id, $report->message_author_id);
        $this->assertSame((string) $luis->id, $report->reporter_id);
        $this->assertSame(ReportReason::Offensive, $report->reason);
        $this->assertSame('Me insulta', $report->note);
        $this->assertNull($report->resolution);
        $copy = $report->context ?? [];
        $this->assertSame([3, 4, 5, 6, 7, 8, 9], array_column($copy, 'number'));
        $this->assertSame(['Tres', 'Cuatro', 'Cinco', 'Seis, el malo', 'Siete', 'Ocho', 'Nueve'], array_column($copy, 'body'));
        $this->assertSame([false, false, false, true, false, false, false], array_column($copy, 'reported'));
        $this->assertSame('account:'.$ana->id, $copy[3]['signer']);

        // Changing the conversation afterwards never changes the copy
        $this->messages->deleteMessage($luis, (string) MessagingEntryModel::query()->where('conversation_id', $id->value)->where('number', 7)->value('id'));
        $this->assertSame('Siete', MessagingReportModel::query()->sole()->context[4]['body'] ?? null);
    }

    public function test_the_copy_names_people_when_it_is_shown_and_never_keeps_deleted_text(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $id = $this->messages->start($ana, null, [$this->handle($luis)], 'Hola');
        $gone = $this->messages->post($ana, $id, 'Me arrepiento');
        $this->messages->deleteMessage($ana, $gone->id);
        $reported = $this->messages->post($ana, $id, 'Feo');

        $this->reports->report($luis, $reported->id, ReportReason::Harassment, null);
        $copy = $this->moderation->copy((string) MessagingReportModel::query()->value('id'));

        $this->assertNotNull($copy);
        $this->assertSame(['Hola', null, 'Feo'], array_column($copy->entries, 'text'));
        $this->assertSame('Ana', $copy->entries[2]['signer']);
        $this->assertTrue($copy->entries[2]['reported']);
        $this->assertSame('Ana', $copy->authorName);
        $this->assertSame('Acoso', $copy->reason);
        $this->assertNull($copy->note);
        $this->assertNull($copy->signedAs);

        $ana->forceFill(['display_name' => "\u{00A0}"])->save();
        $unnamed = $this->moderation->copy((string) MessagingReportModel::query()->value('id'));
        $this->assertSame(__('messaging.people.erased'), $unnamed?->authorName);
    }

    public function test_only_somebody_elses_message_still_shown_can_be_reported_and_only_once(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $id = $this->messages->start($ana, null, [$this->handle($luis)], 'Hola');
        $mine = $this->messages->post($luis, $id, 'Mío');
        $deleted = $this->messages->post($ana, $id, 'Borrado');
        $this->messages->deleteMessage($ana, $deleted->id);
        $first = $this->firstEntryId($id);

        $this->assertRefused(ConversationRefusedException::NOT_REPORTABLE, fn () => $this->reports->report($luis, $mine->id, ReportReason::Spam, null));
        $this->assertRefused(ConversationRefusedException::NOT_REPORTABLE, fn () => $this->reports->report($luis, $deleted->id, ReportReason::Spam, null));

        $this->reports->report($luis, $first, ReportReason::Spam, null);
        $this->assertRefused(ConversationRefusedException::ALREADY_REPORTED, fn () => $this->reports->report($luis, $first, ReportReason::Other, null));
        $this->assertSame(1, MessagingReportModel::query()->count());
    }

    public function test_an_outsider_and_a_made_up_id_get_the_same_not_found(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $eva = $this->person('Eva');
        $id = $this->messages->start($ana, null, [$this->handle($luis)], 'Hola');

        foreach ([$this->firstEntryId($id), '0193b3a4-0000-7000-8000-000000000000', 'not-a-uuid'] as $entryId) {
            try {
                $this->reports->report($eva, $entryId, ReportReason::Spam, null);
                $this->fail('An outsider reported a message.');
            } catch (ConversationNotFoundException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(0, MessagingReportModel::query()->count());
    }

    public function test_the_thread_offers_reporting_until_one_has_reported(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $id = $this->messages->start($ana, null, [$this->handle($luis)], 'Hola');
        $reply = $this->messages->post($luis, $id, 'Buenas');
        $reader = app(ConversationReaderInterface::class);

        $forLuis = $reader->entries($luis, $id, null, null)->entries;
        $this->assertTrue($forLuis[0]->canReport);
        $this->assertFalse($forLuis[1]->canReport);
        $this->assertTrue($reader->entries($ana, $id, null, null)->entries[1]->canReport);

        $this->reports->report($luis, $this->firstEntryId($id), ReportReason::Spam, null);

        $this->assertFalse($reader->entries($luis, $id, null, null)->entries[0]->canReport);
        $this->assertTrue($reader->entries($ana, $id, null, null)->entries[1]->canReport);
        $this->assertSame($reply->id, $reader->entries($ana, $id, null, null)->entries[1]->id);
    }

    public function test_the_moderation_is_told_by_mail_only_of_the_first_open_report_and_never_the_author(): void
    {
        Notification::fake();
        $moderator = $this->editorWithPermissions([MessageModerationInterface::PERMISSION]);
        $ana = $this->editorWithPermissions([MessageModerationInterface::PERMISSION]);
        $ana->forceFill(['display_name' => 'Ana'])->save();
        $luis = $this->person('Luis');
        $eva = $this->person('Eva');
        $id = $this->messages->start($ana, 'Grupo', [$this->handle($luis), $this->handle($eva)], 'Hola');
        $first = $this->firstEntryId($id);

        $this->reports->report($luis, $first, ReportReason::Spam, null);
        $this->reports->report($eva, $first, ReportReason::Offensive, null);

        Notification::assertSentToTimes($moderator, MessageReportedNotification::class, 2);
        Notification::assertNotSentTo($ana, MessageReportedNotification::class);
        $sent = Notification::sent($moderator, MessageReportedNotification::class);
        $this->assertSame(['mail', 'site'], array_values(array_intersect(['mail', 'site'], $sent[0]->via($moderator))));
        $this->assertNotContains('mail', $sent[1]->via($moderator));
    }

    public function test_the_notice_never_carries_the_text_or_who_reported(): void
    {
        Notification::fake();
        $moderator = $this->editorWithPermissions([MessageModerationInterface::PERMISSION]);
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $id = $this->messages->start($ana, null, [$this->handle($luis)], 'Texto secreto');

        $this->reports->report($luis, $this->firstEntryId($id), ReportReason::Spam, 'Nota privada');

        $notice = Notification::sent($moderator, MessageReportedNotification::class)->sole();
        $rendered = json_encode([$notice->toMail($moderator)->render(), $notice->toSiteNotification($moderator)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('Texto secreto', $rendered);
        $this->assertStringNotContainsString('Nota privada', $rendered);
        $this->assertStringNotContainsString('Luis', $rendered);
        $this->assertStringNotContainsString('Ana', $rendered);
    }

    public function test_hiding_takes_the_text_away_answers_every_open_report_and_tells_only_the_author_why(): void
    {
        $moderator = $this->editorWithPermissions([MessageModerationInterface::PERMISSION]);
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $eva = $this->person('Eva');
        $id = $this->messages->start($ana, 'Grupo', [$this->handle($luis), $this->handle($eva)], 'Hola');
        $first = $this->firstEntryId($id);
        $this->reports->report($luis, $first, ReportReason::Spam, null);
        $this->reports->report($eva, $first, ReportReason::Spam, null);
        $report = (string) MessagingReportModel::query()->where('reporter_id', $luis->id)->value('id');

        $this->assertTrue($this->moderation->hide((string) $moderator->id, $report, 'Publicidad')->isDone());

        $entry = MessagingEntryModel::query()->findOrFail($first);
        $this->assertNull($entry->body);
        $this->assertNotNull($entry->hidden_at);
        $this->assertSame('Publicidad', $entry->hidden_reason);
        $this->assertSame(2, MessagingReportModel::query()->where('resolution', ReportResolution::Hidden->value)->where('resolved_by', $moderator->id)->count());

        $reader = app(ConversationReaderInterface::class);
        $this->assertSame('Publicidad', $reader->entries($ana, $id, null, null)->entries[0]->hiddenReason);
        $this->assertNull($reader->entries($luis, $id, null, null)->entries[0]->hiddenReason);
        $this->assertFalse($reader->entries($luis, $id, null, null)->entries[0]->canReport);

        // A report already answered is not answered again
        $this->assertFalse($this->moderation->hide((string) $moderator->id, $report, 'Otra vez')->isDone());
        $this->assertFalse($this->moderation->dismiss((string) $moderator->id, $report));
        $this->assertSame(ReportResolution::Hidden, MessagingReportModel::query()->findOrFail($report)->resolution);
    }

    public function test_a_report_answered_by_another_moderator_meanwhile_is_not_answered_again(): void
    {
        $moderator = $this->editorWithPermissions([MessageModerationInterface::PERMISSION]);
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $id = $this->messages->start($ana, null, [$this->handle($luis)], 'Hola');
        $this->reports->report($luis, $this->firstEntryId($id), ReportReason::Spam, null);
        $report = (string) MessagingReportModel::query()->value('id');

        $this->assertTrue($this->moderation->dismiss((string) $moderator->id, $report));
        $this->assertFalse($this->moderation->hide((string) $moderator->id, $report, 'Tarde')->isDone());

        $this->assertSame(ReportResolution::NoAction, MessagingReportModel::query()->sole()->resolution);
        $this->assertNull(MessagingEntryModel::query()->findOrFail($this->firstEntryId($id))->hidden_at);
    }

    public function test_dismissing_answers_one_report_and_reads_the_queue_notice_once_nothing_waits(): void
    {
        $moderator = $this->editorWithPermissions([MessageModerationInterface::PERMISSION]);
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $eva = $this->person('Eva');
        $id = $this->messages->start($ana, 'Grupo', [$this->handle($luis), $this->handle($eva)], 'Hola');
        $first = $this->firstEntryId($id);
        $this->reports->report($luis, $first, ReportReason::Spam, null);
        $this->reports->report($eva, $first, ReportReason::Spam, null);
        [$one, $two] = MessagingReportModel::query()->orderBy('created_at')->orderBy('id')->pluck('id')->map(static fn (mixed $id): string => (string) $id)->all();
        $notice = static fn (): SiteNotificationModel => SiteNotificationModel::query()
            ->where('user_id', $moderator->id)
            ->where('category', CoreMailCategories::MESSAGE_REPORTS)
            ->latest('created_at')
            ->firstOrFail();

        $this->assertTrue($this->moderation->dismiss((string) $moderator->id, $one));
        $this->assertNull($notice()->read_at);
        $this->assertNull(MessagingEntryModel::query()->findOrFail($first)->hidden_at);

        $this->assertTrue($this->moderation->dismiss((string) $moderator->id, $two));
        $this->assertSame(2, MessagingReportModel::query()->where('resolution', ReportResolution::NoAction->value)->count());
        $this->assertNotNull($notice()->read_at);
    }

    public function test_withdrawn_messages_keep_the_account_reading_but_not_writing_until_the_time_is_up(): void
    {
        $moderator = $this->editorWithPermissions([MessageModerationInterface::PERMISSION]);
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $eva = $this->person('Eva');
        $id = $this->messages->start($ana, null, [$this->handle($luis)], 'Hola');
        $this->reports->report($luis, $this->firstEntryId($id), ReportReason::Harassment, null);

        $this->assertTrue($this->moderation->restrict((string) $moderator->id, (string) MessagingReportModel::query()->value('id'), 7, 'Acoso repetido')->isDone());

        $this->assertRefused(ConversationRefusedException::BARRED, fn () => $this->messages->post($ana, $id, 'Otra vez'));
        $this->assertRefused(ConversationRefusedException::BARRED, fn () => $this->messages->start($ana, null, [$this->handle($eva)], 'Hola'));
        $this->assertCount(1, app(ConversationReaderInterface::class)->entries($ana, $id, null, null)->entries);
        // The others keep writing
        $this->messages->post($luis, $id, 'Sigo aquí');
        // Others may still write to her, but she adds nobody
        $group = $this->messages->start($luis, 'Grupo', [$this->handle($ana)], 'Hola');
        $this->assertRefused(ConversationRefusedException::BARRED, fn () => $this->messages->addPeople($ana, $group, [$this->handle($eva)]));

        $this->travel(8)->days();
        $this->messages->post($ana, $id, 'Ya puedo');
        $this->assertSame(3, MessagingEntryModel::query()->where('conversation_id', $id->value)->count());
    }

    public function test_messages_are_withdrawn_only_from_an_account_the_moderator_could_edit(): void
    {
        $moderator = $this->editorWithPermissions([MessageModerationInterface::PERMISSION]);
        $admin = UserModel::factory()->admin()->create(['display_name' => 'Administración', 'email_verified_at' => now()]);
        UserProfileModel::query()->whereKey($admin->id)->update(['visibility' => 'public']);
        $luis = $this->person('Luis');
        $id = $this->messages->start($admin, null, [$this->handle($luis)], 'Hola');
        $this->reports->report($luis, $this->firstEntryId($id), ReportReason::Offensive, null);
        $report = (string) MessagingReportModel::query()->value('id');

        $this->assertFalse($this->moderation->mayRestrict((string) $moderator->id, (string) $admin->id));
        $this->assertFalse($this->moderation->restrict((string) $moderator->id, $report, 7, 'No')->isDone());
        $this->assertSame(0, MessagingRestrictionModel::query()->count());
    }

    public function test_a_withdrawal_lasts_one_to_ninety_days(): void
    {
        $restrictions = app(MessagingRestrictions::class);
        $user = $this->person('Ana');

        foreach ([0, 91] as $days) {
            try {
                $restrictions->restrict((string) $user->id, $days, null, null);
                $this->fail("A withdrawal of {$days} days was stored.");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $restrictions->restrict((string) $user->id, 90, null, null);
        $this->assertTrue($restrictions->isRestricted((string) $user->id));
    }

    public function test_nobody_answers_a_report_about_their_own_message(): void
    {
        $ana = $this->editorWithPermissions([MessageModerationInterface::PERMISSION]);
        $ana->forceFill(['display_name' => 'Ana'])->save();
        $luis = $this->person('Luis');
        $id = $this->messages->start($ana, null, [$this->handle($luis)], 'Hola');
        $this->reports->report($luis, $this->firstEntryId($id), ReportReason::Spam, null);
        $report = (string) MessagingReportModel::query()->value('id');

        $this->assertFalse($this->moderation->hide((string) $ana->id, $report, 'Nada')->isDone());
        $this->assertFalse($this->moderation->dismiss((string) $ana->id, $report));
        $this->assertFalse($this->moderation->restrict((string) $ana->id, $report, 3, 'Nada')->isDone());
        $this->assertNull(MessagingReportModel::query()->sole()->resolution);
        $this->assertSame(0, MessagingRestrictionModel::query()->count());
    }

    public function test_erasing_an_account_forgets_its_reports_the_reports_about_it_and_its_withdrawals(): void
    {
        $moderator = $this->editorWithPermissions([MessageModerationInterface::PERMISSION]);
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $id = $this->messages->start($ana, null, [$this->handle($luis)], 'Hola');
        $reply = $this->messages->post($luis, $id, 'Buenas');
        $this->reports->report($luis, $this->firstEntryId($id), ReportReason::Spam, null);
        $this->reports->report($ana, $reply->id, ReportReason::Spam, null);
        $this->moderation->restrict((string) $moderator->id, (string) MessagingReportModel::query()->where('reporter_id', $luis->id)->value('id'), 3, 'x');

        app(MessagingErasureInterface::class)->forget((string) $ana->id);

        $this->assertSame(0, MessagingReportModel::query()->count());
        $this->assertSame(0, MessagingRestrictionModel::query()->count());
    }

    public function test_erasing_an_account_takes_its_text_out_of_the_copies_of_other_reports(): void
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $eva = $this->person('Eva');
        $id = $this->messages->start($ana, 'Grupo', [$this->handle($luis), $this->handle($eva)], 'Lo de Ana');
        $reported = $this->messages->post($luis, $id, 'Lo de Luis');
        $this->reports->report($eva, $reported->id, ReportReason::Offensive, null);

        app(MessagingErasureInterface::class)->forget((string) $ana->id);

        $copy = MessagingReportModel::query()->sole()->context ?? [];
        $this->assertSame([null, 'Lo de Luis'], array_column($copy, 'body'));
    }

    public function test_resolved_reports_and_ended_withdrawals_are_pruned_after_their_time(): void
    {
        $moderator = $this->editorWithPermissions([MessageModerationInterface::PERMISSION]);
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $id = $this->messages->start($ana, null, [$this->handle($luis)], 'Uno');
        $second = $this->messages->post($ana, $id, 'Dos');
        $this->reports->report($luis, $this->firstEntryId($id), ReportReason::Spam, null);
        $this->reports->report($luis, $second->id, ReportReason::Spam, null);
        $old = (string) MessagingReportModel::query()->where('message_id', $this->firstEntryId($id))->value('id');
        $this->moderation->dismiss((string) $moderator->id, $old);
        $this->moderation->restrict((string) $moderator->id, $old, 1, 'x');

        $this->travel(MessagingRules::REPORT_RETENTION_DAYS + 2)->days();
        $this->assertSame(0, Artisan::call('messages:prune'));

        // The open one waits for an answer however old it is
        $this->assertSame([$second->id], MessagingReportModel::query()->pluck('message_id')->all());
        $this->assertSame(0, MessagingRestrictionModel::query()->count());
    }

    private function assertRefused(string $reason, callable $action): void
    {
        try {
            $action();
            $this->fail("Expected the refusal {$reason}.");
        } catch (ConversationRefusedException $exception) {
            $this->assertSame($reason, $exception->reason);
        }
    }

    private function firstEntryId(ConversationId $id): string
    {
        return (string) MessagingEntryModel::query()->where('conversation_id', $id->value)->where('number', 1)->value('id');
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
