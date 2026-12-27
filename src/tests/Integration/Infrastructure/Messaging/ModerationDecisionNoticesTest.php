<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\Messaging;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Messaging\Services\MessageModerationInterface;
use App\Application\Messaging\Services\MessageReportsInterface;
use App\Application\Messaging\Services\MessagingErasureInterface;
use App\Application\Messaging\Services\MessagingSettingsServiceInterface;
use App\Application\Messaging\Services\PrivateMessagesInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Application\Services\UserServiceInterface;
use App\Application\SiteNotifications\DTOs\SiteNotificationDTO;
use App\Domain\Messaging\Enums\MessagingOpenTo;
use App\Domain\Messaging\Enums\ModerationOutcome;
use App\Domain\Messaging\Enums\ReportReason;
use App\Domain\Messaging\Exceptions\ConversationRefusedException;
use App\Domain\Messaging\ValueObjects\ConversationId;
use App\Domain\Moderation\Exceptions\InvalidDecisionReasonException;
use App\Infrastructure\Mail\Preferences\CoreMailCategories;
use App\Infrastructure\Messaging\Services\MessagingRestrictions;
use App\Infrastructure\Moderation\DecisionNotices;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingEntryModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingReportModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingRestrictionModel;
use App\Infrastructure\Persistence\Eloquent\Models\SiteNotificationModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserProfileModel;
use App\Notifications\Moderation\PrivateMessagesWithdrawnNotification;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Authorization\CreatesUsersWithPermissions;
use Tests\Support\Moderation\ReadsDecisionNotices;
use Tests\TestCase;

/**
 * Whoever the moderation of private messages decides about is told why (core#1317): a message hidden, private
 * messages withdrawn or given back. Delivered for real, by mail and in the bell.
 */
final class ModerationDecisionNoticesTest extends TestCase
{
    use CreatesUsersWithPermissions;
    use LazilyRefreshDatabase;
    use ReadsDecisionNotices;

    private const string TITLE = 'Grupo del sábado';

    private const string TEXT = 'Compra mis dados';

    private const string REASON = 'Es publicidad o spam.';

    private UserModel $moderator;

    private UserModel $author;

    private UserModel $reporter;

    private MessageModerationInterface $moderation;

    private ConversationId $conversation;

    private string $message;

    private string $report;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('es');
        $this->travelTo('2026-12-26 10:00:00 UTC');
        app(MessagingSettingsServiceInterface::class)->save(MessagingOpenTo::PublicNames);
        $this->reviewsAt();
        $this->moderation = app(MessageModerationInterface::class);
        $this->moderator = $this->editorWithPermissions([MessageModerationInterface::PERMISSION]);
        $this->moderator->forceFill(['name' => 'Marta Moderadora', 'display_name' => 'Marta'])->save();
        $this->author = $this->person('Ana');
        $this->reporter = $this->person('Luisa Denunciante');
        $this->conversation = app(PrivateMessagesInterface::class)->start($this->author, self::TITLE, [$this->handle($this->reporter)], self::TEXT);
        $this->message = (string) MessagingEntryModel::query()->where('conversation_id', $this->conversation->value)->value('id');
        app(MessageReportsInterface::class)->report($this->reporter, $this->message, ReportReason::Spam, 'Nota de la denuncia');
        $this->report = (string) MessagingReportModel::query()->value('id');
        $this->forgetMailsSent();
    }

    public function test_the_author_of_a_hidden_message_is_told_why_by_mail_and_in_the_bell(): void
    {
        $this->travelTo('2026-12-27 18:00:00 UTC');

        $this->assertTrue($this->hide());

        [$mail] = $this->mailsTo($this->author);
        $this->assertCount(1, $this->mailsTo($this->author));
        $this->assertSame('La moderación ha ocultado un mensaje privado tuyo', $mail['subject']);
        $this->assertStringContainsString('escribiste el 26/12/2026 11:00', $mail['text']);
        $this->assertStringContainsString('Motivo: '.self::REASON, $mail['text']);
        $this->assertStringContainsString('escribiendo a '.self::REVIEW_ADDRESS, $mail['text']);
        $this->assertStringContainsString('/mensajes/'.$this->conversation->value, $mail['text']);

        [$notice] = $this->bell();
        $this->assertCount(1, $this->bell());
        $this->assertSame('La moderación ha ocultado un mensaje privado tuyo', $notice->title);
        $this->assertSame('Motivo: '.self::REASON.' Si no estás de acuerdo, puedes pedir que se revise escribiendo a '.self::REVIEW_ADDRESS.'.', $notice->body);
        $this->assertSame('/mensajes/'.$this->conversation->value, $notice->url);
        $this->assertTrue((bool) $notice->is_private);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function decisions(): iterable
    {
        yield 'hidden' => ['hide'];
        yield 'withdrawn' => ['restrict'];
        yield 'given back' => ['restrictAndGiveBack'];
    }

    #[DataProvider('decisions')]
    public function test_no_notice_says_who_decided_who_reported_nor_what_the_message_said(string $decide): void
    {
        $this->assertTrue($this->{$decide}());

        $said = json_encode([$this->mailsTo($this->author), array_map(static fn ($notice): array => $notice->toArray(), $this->bell())], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $this->assertNotSame([], $this->mailsTo($this->author));
        foreach (['Marta', $this->moderator->email, 'Luisa', $this->reporter->email, 'Nota de la denuncia', self::TEXT, self::TITLE, 'denuncia', (string) $this->moderator->id, (string) $this->reporter->id] as $secret) {
            $this->assertStringNotContainsStringIgnoringCase($secret, $said);
        }
        // Nor is anybody else told anything
        $this->assertSame([], $this->mailsTo($this->reporter));
        $this->assertSame([], $this->bellOf($this->reporter, CoreMailCategories::DECISIONS));
    }

    public function test_without_an_address_the_person_is_sent_to_the_association(): void
    {
        $this->reviewsAt('');
        app(SettingsServiceInterface::class)->set('contact_email', '');

        $this->hide();

        $this->assertStringContainsString('puedes pedir a la asociación que se revise', $this->mailsTo($this->author)[0]['text']);
    }

    public function test_the_contact_address_stands_in_for_the_legal_one(): void
    {
        $this->reviewsAt('');
        app(SettingsServiceInterface::class)->set('contact_email', 'hola@example.test');

        $this->hide();

        $this->assertStringContainsString('escribiendo a hola@example.test', $this->mailsTo($this->author)[0]['text']);
    }

    public function test_a_reason_is_text_and_never_opens_a_link(): void
    {
        $this->hide('Mira [esto](https://malo.test) y *esto*');

        $mail = $this->mailsTo($this->author)[0];
        $this->assertStringNotContainsString('href="https://malo.test"', $mail['html']);
        $this->assertStringContainsString('Motivo: Mira [esto](https://malo.test) y *esto*', $mail['text']);
    }

    public function test_a_long_reason_is_cut_in_the_bell_but_never_how_to_ask_for_a_review(): void
    {
        $long = trim(str_repeat('palabra ', 60));

        $this->hide($long);

        $body = (string) $this->bell()[0]->body;
        $this->assertLessThanOrEqual(SiteNotificationDTO::BODY_MAX_LENGTH, mb_strlen($body));
        $this->assertStringEndsWith('escribiendo a '.self::REVIEW_ADDRESS.'.', $body);
        $this->assertStringContainsString('…', $body);
        $this->assertStringContainsString($long, $this->mailsTo($this->author)[0]['text']);
    }

    #[DataProvider('decisions')]
    public function test_a_decision_without_a_readable_reason_is_refused_and_changes_nothing(string $decide): void
    {
        try {
            $this->{$decide}("\u{200B} \u{3164}");
            $this->fail('A decision went through without a reason.');
        } catch (InvalidDecisionReasonException) {
            $this->addToAssertionCount(1);
        }

        $this->assertNull(MessagingEntryModel::query()->findOrFail($this->message)->hidden_at);
        $this->assertNull(MessagingReportModel::query()->sole()->resolution);
        $this->assertSame(0, MessagingRestrictionModel::query()->count());
        $this->assertSame([], $this->mailsTo($this->author));
    }

    public function test_nothing_the_moderation_wrote_waits_in_the_queue(): void
    {
        $this->holdTheQueue();

        $this->hide();
        $this->restrict();

        $this->assertCount(4, $this->waitingNotices(), 'One job per channel and decision.');
        $waiting = implode('', $this->waitingNotices());
        foreach ([self::REASON, 'spam', self::TEXT, (string) $this->moderator->id, (string) $this->reporter->id, $this->author->email] as $secret) {
            $this->assertStringNotContainsString($secret, $waiting);
        }
        $this->workTheQueue();
        $this->assertCount(2, $this->mailsTo($this->author));
        $this->assertCount(2, $this->bell());
    }

    public function test_a_mail_that_fails_is_tried_again_without_repeating_the_bell(): void
    {
        $failures = 2;
        Event::listen(NotificationSending::class, static function (NotificationSending $event) use (&$failures): void {
            if ($event->channel === 'mail' && $failures-- > 0) {
                throw new RuntimeException('The provider does not answer.');
            }
        });
        $this->holdTheQueue();

        $this->hide();
        $this->workTheQueue();

        $this->assertCount(1, $this->mailsTo($this->author));
        $this->assertCount(1, $this->bell());
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function whoIsNotTold(): iterable
    {
        yield 'deactivated' => ['deactivated'];
        yield 'anonymized' => ['anonymized'];
        yield 'message gone' => ['message'];
    }

    #[DataProvider('whoIsNotTold')]
    public function test_it_is_checked_again_when_it_is_delivered(string $meanwhile): void
    {
        $this->holdTheQueue();
        $this->hide();
        match ($meanwhile) {
            'deactivated' => $this->author->delete(),
            'anonymized' => app(UserServiceInterface::class)->anonymize((string) $this->author->id),
            default => DB::table('messaging_conversations')->where('id', $this->conversation->value)->delete(),
        };

        $this->workTheQueue();

        $this->assertSame([], $this->mailsTo($this->author));
        $this->assertSame([], $this->bell());
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function decisionsAndWhoIsNotTold(): iterable
    {
        foreach (['hide', 'restrict', 'giveBack'] as $decide) {
            foreach (['deactivated', 'anonymized', 'bot', 'impersonating'] as $meanwhile) {
                yield $decide.', '.$meanwhile => [$decide, $meanwhile];
            }
        }
    }

    #[DataProvider('decisionsAndWhoIsNotTold')]
    public function test_no_decision_is_told_to_whoever_cannot_be_told_when_it_is_delivered(string $decide, string $meanwhile): void
    {
        if ($decide === 'giveBack') {
            $this->restrict();
            $this->forgetMailsSent();
        }
        $told = count($this->bell());
        $this->holdTheQueue();
        $this->assertTrue($this->{$decide}());
        match ($meanwhile) {
            'deactivated' => $this->author->delete(),
            'anonymized' => app(UserServiceInterface::class)->anonymize((string) $this->author->id),
            'bot' => DB::table('users')->where('id', $this->author->id)->update(['bot_key' => 'core.test']),
            default => $this->mock(ImpersonationContextInterface::class)->shouldReceive('isActive')->andReturnTrue(),
        };

        $this->workTheQueue();

        $this->assertSame([], $this->mailsTo($this->author));
        $this->assertLessThanOrEqual($told, count($this->bell()));
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_given_back_while_the_withdrawal_is_being_told_never_says_only_the_second(): void
    {
        $this->holdTheQueue();
        $this->restrict();
        $ended = false;
        DB::listen(function (QueryExecuted $query) use (&$ended): void {
            if (! $ended && str_contains($query->sql, 'update') && str_contains($query->sql, 'told_at')) {
                $ended = true;
                $this->giveBack();
            }
        });

        $this->workTheQueue();

        $this->assertTrue($ended);
        $this->assertSame([
            'La moderación te ha retirado los mensajes privados hasta el 02/01/2027 11:00',
            'Ya puedes volver a escribir mensajes privados',
        ], array_column($this->mailsTo($this->author), 'subject'));
    }

    public function test_a_failure_while_reading_what_to_say_loses_neither_the_mail_nor_the_bell(): void
    {
        $this->holdTheQueue();
        $this->hide();
        $failures = 2;
        DB::listen(static function (QueryExecuted $query) use (&$failures): void {
            if (str_contains($query->sql, 'messaging_participants') && $failures-- > 0) {
                throw new RuntimeException('The database went away.');
            }
        });

        $this->workTheQueue();

        $this->assertCount(1, $this->mailsTo($this->author));
        $this->assertCount(1, $this->bell());
    }

    public function test_whoever_decides_hears_that_the_notice_could_not_wait_in_the_queue(): void
    {
        config()->set('queue.default', 'nowhere');

        $this->assertSame(ModerationOutcome::DoneWithoutTelling, $this->moderation->hide((string) $this->moderator->id, $this->report, self::REASON));
        $this->assertSame(ModerationOutcome::DoneWithoutTelling, $this->moderation->restrict((string) $this->moderator->id, $this->report, 7, self::REASON));
        $this->assertSame(ModerationOutcome::DoneWithoutTelling, $this->moderation->giveBack((string) $this->moderator->id, $this->report));
    }

    public function test_a_message_its_author_had_deleted_already_tells_nothing(): void
    {
        app(PrivateMessagesInterface::class)->deleteMessage($this->author, $this->message);

        $this->assertTrue($this->hide());

        $this->assertSame([], $this->mailsTo($this->author));
        $this->assertSame([], $this->bell());
    }

    public function test_whoever_left_the_conversation_is_taken_to_their_messages(): void
    {
        app(PrivateMessagesInterface::class)->leave($this->author, $this->conversation);

        $this->hide();

        $this->assertSame('/mensajes', $this->bell()[0]->url);
        $this->assertStringNotContainsString($this->conversation->value, $this->mailsTo($this->author)[0]['text']);
    }

    public function test_whoever_loses_private_messages_is_told_why_and_until_when(): void
    {
        $this->assertTrue($this->restrict());

        [$mail] = $this->mailsTo($this->author);
        $this->assertSame('La moderación te ha retirado los mensajes privados hasta el 02/01/2027 11:00', $mail['subject']);
        $this->assertStringContainsString('Motivo: '.self::REASON, $mail['text']);
        $this->assertStringContainsString('escribiendo a '.self::REVIEW_ADDRESS, $mail['text']);
        [$notice] = $this->bell();
        $this->assertSame('La moderación te ha retirado los mensajes privados hasta el 02/01/2027 11:00', $notice->title);
        $this->assertStringStartsWith('Motivo: '.self::REASON, (string) $notice->body);
        $this->assertSame('/mensajes', $notice->url);
        $this->assertTrue((bool) $notice->is_private);
    }

    public function test_a_shorter_withdrawal_on_top_of_a_longer_one_says_when_it_really_ends(): void
    {
        $this->restrict(days: 30);
        $this->restrict(days: 1);

        $this->assertStringEndsWith('hasta el 25/01/2027 11:00', $this->mailsTo($this->author)[1]['subject']);
    }

    public function test_private_messages_given_back_early_can_be_written_again_and_the_person_is_told(): void
    {
        $this->restrict();
        $this->assertTrue($this->moderation->mayGiveBack((string) $this->moderator->id, (string) $this->author->id));

        $this->assertTrue($this->giveBack());

        $this->assertFalse(app(MessagingRestrictions::class)->isRestricted((string) $this->author->id));
        $this->assertFalse($this->moderation->mayGiveBack((string) $this->moderator->id, (string) $this->author->id));
        app(PrivateMessagesInterface::class)->post($this->author, $this->conversation, 'Ya puedo');
        $mail = $this->mailsTo($this->author)[1];
        $this->assertSame('Ya puedes volver a escribir mensajes privados', $mail['subject']);
        $this->assertSame('Ya puedes volver a escribir mensajes privados', $this->bell()[1]->title);
        $this->assertNull($this->bell()[1]->body);
        $this->assertTrue((bool) $this->bell()[1]->is_private);
        // Nothing is left to give back
        $this->assertFalse($this->giveBack());
        $this->assertCount(2, $this->mailsTo($this->author));
    }

    public function test_taken_and_given_back_before_the_notice_leaves_says_nothing(): void
    {
        $this->holdTheQueue();
        $this->restrict();
        $this->giveBack();

        $this->workTheQueue();

        $this->assertSame([], $this->mailsTo($this->author));
        $this->assertSame([], $this->bell());
    }

    public function test_withdrawn_again_before_the_good_news_leaves_only_tells_of_the_new_withdrawal(): void
    {
        $this->restrict();
        $this->holdTheQueue();
        $this->giveBack();
        $this->restrict('Has vuelto a enviar publicidad.', 30);

        $this->workTheQueue();

        $this->assertSame([
            'La moderación te ha retirado los mensajes privados hasta el 02/01/2027 11:00',
            'La moderación te ha retirado los mensajes privados hasta el 25/01/2027 11:00',
        ], array_column($this->mailsTo($this->author), 'subject'));
    }

    public function test_a_withdrawal_already_over_when_its_notice_is_delivered_says_nothing(): void
    {
        $this->holdTheQueue();
        $this->restrict(days: 1);
        $this->travelTo('2026-12-28 10:00:00 UTC');

        $this->workTheQueue();

        $this->assertSame([], $this->mailsTo($this->author));
    }

    /** Written before core#1317 as notes for the moderation only */
    public function test_a_withdrawal_from_before_the_notices_tells_nothing_when_it_ends_early(): void
    {
        $this->oldWithdrawal();

        $this->assertTrue($this->giveBack());

        $this->assertFalse(app(MessagingRestrictions::class)->isRestricted((string) $this->author->id));
        $this->assertSame([], $this->mailsTo($this->author));
        $this->assertSame([], $this->bell());
    }

    public function test_the_reason_of_an_old_withdrawal_never_leaves_even_when_asked_for(): void
    {
        $this->oldWithdrawal();

        app(DecisionNotices::class)->tell((string) $this->author->id, new PrivateMessagesWithdrawnNotification((string) MessagingRestrictionModel::query()->value('id')));

        $this->assertSame([], $this->mailsTo($this->author));
        $this->assertSame([], $this->bell());
    }

    public function test_only_whoever_could_take_them_away_gives_them_back(): void
    {
        $this->restrict();
        $admin = UserModel::factory()->admin()->create(['display_name' => 'Administración']);
        $theirs = MessagingReportModel::query()->create(['message_author_id' => $admin->id, 'reporter_id' => $this->reporter->id, 'reason' => 'spam', 'context' => []]);
        app(MessagingRestrictions::class)->restrict((string) $admin->id, 7, null, null);

        $this->assertFalse($this->moderation->mayGiveBack((string) $this->moderator->id, (string) $admin->id));
        $this->assertFalse($this->moderation->giveBack((string) $this->moderator->id, $theirs->id)->isDone());
        $this->assertTrue(app(MessagingRestrictions::class)->isRestricted((string) $admin->id));
        // Nor does anybody to themselves
        $this->assertFalse($this->moderation->giveBack((string) $this->author->id, $this->report)->isDone());
        $this->assertTrue(app(MessagingRestrictions::class)->isRestricted((string) $this->author->id));
        $this->assertFalse($this->moderation->giveBack((string) $this->moderator->id, (string) Str::uuid())->isDone());
    }

    public function test_a_withdrawal_given_back_is_forgotten_after_its_time(): void
    {
        $this->restrict(days: 90);
        $this->giveBack();

        $this->travelTo('2027-06-26 10:00:00 UTC');
        Artisan::call('messages:prune');

        $this->assertSame(0, MessagingRestrictionModel::query()->count());
    }

    public function test_erasing_the_author_takes_the_reason_away_too(): void
    {
        $this->hide();

        app(MessagingErasureInterface::class)->forget((string) $this->author->id);

        $this->assertNull(MessagingEntryModel::query()->findOrFail($this->message)->hidden_reason);
    }

    public function test_the_person_still_cannot_write_while_they_are_withdrawn(): void
    {
        $this->restrict();

        $this->expectException(ConversationRefusedException::class);

        app(PrivateMessagesInterface::class)->post($this->author, $this->conversation, 'Otra vez');
    }

    private function hide(string $reason = self::REASON): bool
    {
        return $this->moderation->hide((string) $this->moderator->id, $this->report, $reason)->isDone();
    }

    private function restrict(string $reason = self::REASON, int $days = 7): bool
    {
        return $this->moderation->restrict((string) $this->moderator->id, $this->report, $days, $reason)->isDone();
    }

    private function giveBack(): bool
    {
        return $this->moderation->giveBack((string) $this->moderator->id, $this->report)->isDone();
    }

    private function restrictAndGiveBack(string $reason = self::REASON): bool
    {
        return $this->restrict($reason) && $this->giveBack();
    }

    private function oldWithdrawal(): void
    {
        DB::table('messaging_restrictions')->insert([
            'id' => (string) Str::uuid(),
            'user_id' => (string) $this->author->id,
            'until' => now()->addDays(30),
            'by' => (string) $this->moderator->id,
            'reason' => 'Luisa se ha quejado de ella',
            'created_at' => now(),
        ]);
    }

    /**
     * @return list<SiteNotificationModel>
     */
    private function bell(): array
    {
        return $this->bellOf($this->author, CoreMailCategories::DECISIONS);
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
