<?php

declare(strict_types=1);

namespace Tests\Feature\AccountDeletion;

use App\Application\AccountDeletion\DTOs\DeactivatedAccountsSweepDTO;
use App\Application\AccountDeletion\Services\DeactivatedAccountsInterface;
use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Mail\Services\MailPauseServiceInterface;
use App\Application\Mail\Services\MailPreferenceServiceInterface;
use App\Application\PersonalData\DTOs\AnonymizationResultDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\Services\PersonalDataReaderInterface;
use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Application\Services\UserServiceInterface;
use App\Application\SiteNotifications\Services\SiteNotificationPreferenceServiceInterface;
use App\Domain\AccountDeletion\Enums\AccountDeletionReason;
use App\Domain\Events\UserAnonymized;
use App\Domain\Mail\Enums\EmailStatus;
use App\Domain\Mail\Enums\MailPauseDuration;
use App\Domain\Mail\Repositories\EmailLogRepositoryInterface;
use App\Domain\Mail\Repositories\MailPauseRepositoryInterface;
use App\Domain\Mail\Repositories\MailPreferenceRepositoryInterface;
use App\Domain\PersonalData\Exceptions\PersonalDataErasureFailedException;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Domain\SiteNotifications\Repositories\SiteNotificationPreferenceRepositoryInterface;
use App\Filament\Pages\ModulesPage;
use App\Filament\Pages\PersonalDataPage;
use App\Infrastructure\Mail\Preferences\CoreMailCategories;
use App\Infrastructure\Persistence\Eloquent\Models\AccountDeletionModel;
use App\Infrastructure\Persistence\Eloquent\Models\DeactivatedAccountModel;
use App\Infrastructure\Persistence\Eloquent\Models\DeactivatedAccountNoticeModel;
use App\Infrastructure\Persistence\Eloquent\Models\EmailLogModel;
use App\Infrastructure\Persistence\Eloquent\Models\SiteNotificationModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\Sources\AccountPersonalDataSource;
use App\Notifications\AccountDeletion\DeactivatedAccountsNotification;
use Closure;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\Support\PersonalData\FakePersonalDataSource;
use Tests\Support\PersonalData\OffersPersonalDataSources;
use Tests\Support\Privacy\FakeRetentionPolicy;
use Tests\TestCase;
use Throwable;

/**
 * The daily run over the accounts the administration deactivated (core#1265). Mails really go to the `array`
 * mailer: whether the notice counts depends on whether it left. The periods: 2 years, told 30 days before.
 */
final class DeactivatedAccountsTest extends TestCase
{
    use LazilyRefreshDatabase;
    use OffersPersonalDataSources;

    private const string DEACTIVATED = '2026-03-10 09:00:00';

    /** 30 days before 2028-03-10 */
    private const string TOLD = '2028-02-09 10:00:00';

    private const string ENDS = '2028-03-10 10:00:00';

    /** @var list<DeactivatedAccountsNotification> the ones that left by mail */
    private array $mails = [];

    private UserModel $admin;

    protected function setUp(): void
    {
        parent::setUp();

        // The migrations first, under the real clock: some stamp the time, which later test classes compare with now
        DB::table('users')->exists();
        Carbon::setTestNow('2026-01-01 10:00:00');
        $this->admin = UserModel::factory()->admin()->create();
        Event::listen(NotificationSent::class, function (NotificationSent $event): void {
            if ($event->channel === 'mail' && $event->response !== null && $event->notification instanceof DeactivatedAccountsNotification) {
                $this->mails[] = $event->notification;
            }
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_a_deactivated_account_is_told_about_and_anonymized_when_its_period_ends(): void
    {
        $user = $this->deactivated(['name' => 'Ana Prueba']);
        $anonymized = [];
        Event::listen(UserAnonymized::class, static function (UserAnonymized $event) use (&$anonymized): void {
            $anonymized[] = $event->userId;
        });

        $this->assertNothingDone($this->sweepOn('2028-02-08 10:00:00'));
        $this->assertSame([1, 0], $this->toldAndErased($this->sweepOn(self::TOLD)));
        $this->assertCount(1, $this->mails);

        // Idempotent: told once, and never before the day
        $this->assertNothingDone($this->sweepOn('2028-02-09 11:00:00'));
        $this->assertNothingDone($this->sweepOn('2028-03-09 10:00:00'));
        $this->assertCount(1, $this->mails);

        $this->assertSame([0, 1], $this->toldAndErased($this->sweepOn(self::ENDS)));
        $this->assertAnonymized($user);
        $this->assertSame([(string) $user->id], $anonymized);
        $this->assertDatabaseCount('deactivated_accounts', 0);

        $this->assertNothingDone($this->sweepOn('2028-03-11 10:00:00'));
        $this->assertCount(1, $this->mails);
    }

    public function test_the_notice_says_how_many_and_when_never_whose_and_leads_to_them(): void
    {
        app()->setLocale('es');
        $this->deactivated(['name' => 'Ana Prueba', 'email' => 'ana@example.org']);
        $this->deactivated(['name' => 'Luis Prueba', 'email' => 'luis@example.org']);

        $this->sweepOn(self::TOLD);

        $this->assertCount(1, $this->mails);
        $mail = $this->mails[0]->toMail($this->admin);
        $lines = implode(' ', array_map(strval(...), $mail->introLines));
        $this->assertSame('Cuentas desactivadas que se van a anonimizar', $mail->subject);
        $this->assertStringContainsString('2 cuentas', $lines);
        $this->assertStringContainsString('10/03/2028', $lines);
        $bell = SiteNotificationModel::query()->where('user_id', $this->admin->id)->sole();
        $this->assertStringContainsString('filters', (string) $bell->url);
        $this->assertSame(url((string) $bell->url), $mail->actionUrl);

        foreach (['Ana', 'Luis', 'example.org'] as $personal) {
            $this->assertStringNotContainsString($personal, $lines.$mail->subject.$mail->actionUrl.$bell->title.$bell->body);
        }
    }

    /**
     * @param  Closure(UserModel): void  $change
     */
    #[DataProvider('accountsThatAreNotForThisRun')]
    public function test_it_never_touches_another_kind_of_account(Closure $change): void
    {
        $user = $this->deactivated();
        $change($user);

        foreach ([self::TOLD, self::ENDS, '2028-04-15 10:00:00', '2028-05-20 10:00:00'] as $day) {
            $this->assertNothingDone($this->sweepOn($day));
        }
        $this->assertDatabaseCount('deactivated_accounts', 0);
    }

    /**
     * @return iterable<string, array{Closure(UserModel): void}>
     */
    public static function accountsThatAreNotForThisRun(): iterable
    {
        yield 'on its way out' => [static function (UserModel $user): void {
            AccountDeletionModel::query()->create(['user_id' => (string) $user->id, 'reason' => AccountDeletionReason::OwnRequest, 'requested_at' => self::DEACTIVATED, 'due_at' => '2026-03-24 09:00:00']);
        }];
        yield 'on its way out for lack of use' => [static function (UserModel $user): void {
            AccountDeletionModel::query()->create(['user_id' => (string) $user->id, 'reason' => AccountDeletionReason::Inactivity, 'requested_at' => self::DEACTIVATED, 'due_at' => '2026-03-24 09:00:00']);
        }];
        yield 'already anonymized' => [static function (UserModel $user): void {
            DB::table('users')->where('id', $user->id)->update(['anonymized_at' => self::DEACTIVATED]);
        }];
        yield 'a bot' => [static function (UserModel $user): void {
            DB::table('users')->where('id', $user->id)->update(['bot_key' => 'forum.robot']);
        }];
        yield 'in use' => [static function (UserModel $user): void {
            DB::table('users')->where('id', $user->id)->update(['deleted_at' => null]);
        }];
    }

    /**
     * @param  Closure(UserModel): void  $change
     */
    #[DataProvider('accountsThatAreNotForThisRun')]
    public function test_one_that_becomes_another_kind_of_account_once_told_is_not_anonymized(Closure $change): void
    {
        $user = $this->deactivated();
        $this->sweepOn(self::TOLD);
        $change($user);
        $anonymizedAt = DB::table('users')->where('id', $user->id)->value('anonymized_at');

        $this->assertNothingDone($this->sweepOn(self::ENDS));

        $this->assertSame($anonymizedAt, DB::table('users')->where('id', $user->id)->value('anonymized_at'));
        $this->assertDatabaseCount('deactivated_accounts', 0);
    }

    public function test_restored_it_no_longer_counts_and_deactivated_again_it_starts_from_zero(): void
    {
        $user = $this->deactivated();
        $this->sweepOn(self::TOLD);
        Carbon::setTestNow('2028-02-20 10:00:00');
        $user->restore();
        $this->assertDatabaseCount('deactivated_accounts', 0);
        $user->delete();

        $this->assertNothingDone($this->sweepOn(self::ENDS));
        $this->assertNothingDone($this->sweepOn('2030-01-20 10:00:00'));
        $this->assertSame([1, 0], $this->toldAndErased($this->sweepOn('2030-01-21 10:00:00')));
        $this->assertSame([0, 1], $this->toldAndErased($this->sweepOn('2030-02-20 10:00:00')));
    }

    /** Restored and deactivated without the model's events: the row stays behind */
    public function test_a_notice_older_than_the_deactivation_is_worth_nothing(): void
    {
        $user = $this->deactivated();
        $this->sweepOn(self::TOLD);
        DB::table('users')->where('id', $user->id)->update(['deleted_at' => '2028-02-20 10:00:00']);

        $this->assertNothingDone($this->sweepOn(self::ENDS));
        $this->assertNotAnonymized($user);
    }

    public function test_accounts_deactivated_long_before_this_existed_get_the_whole_notice(): void
    {
        $user = $this->deactivated(on: '2019-05-01 09:00:00');

        $this->assertSame([1, 0], $this->toldAndErased($this->sweepOn('2026-12-24 09:30:00')));
        $this->assertSame('2027-01-23', $this->row($user)->erases_at?->format('Y-m-d'));
        $this->assertNothingDone($this->sweepOn('2027-01-22 09:30:00'));
        $this->assertSame([0, 1], $this->toldAndErased($this->sweepOn('2027-01-23 09:30:00')));
        $this->assertAnonymized($user);
    }

    public function test_a_shorter_period_anonymizes_nobody_without_the_whole_notice(): void
    {
        $user = $this->deactivated();
        $this->policy(FakeRetentionPolicy::defaults()->with(RetentionPeriodKey::AccountInactivity, 1));

        $this->assertSame([1, 0], $this->toldAndErased($this->sweepOn('2027-12-01 10:00:00')));
        $this->assertNothingDone($this->sweepOn('2027-12-30 10:00:00'));
        $this->assertSame([0, 1], $this->toldAndErased($this->sweepOn('2027-12-31 10:00:00')));
        $this->assertAnonymized($user);
    }

    public function test_a_longer_period_forgets_the_notice(): void
    {
        $user = $this->deactivated();
        $this->sweepOn(self::TOLD);
        $this->policy(FakeRetentionPolicy::defaults()->with(RetentionPeriodKey::AccountInactivity, 5));

        $this->assertNothingDone($this->sweepOn(self::ENDS));

        $this->assertNotAnonymized($user);
        $this->assertDatabaseCount('deactivated_accounts', 0);
    }

    public function test_a_shorter_notice_brings_nobody_forward(): void
    {
        $user = $this->deactivated(on: '2019-05-01 09:00:00');
        $this->sweepOn('2026-12-24 09:30:00');
        $this->policy(FakeRetentionPolicy::defaults()->with(RetentionPeriodKey::InactivityNotice, 7));

        $this->assertNothingDone($this->sweepOn('2027-01-02 09:30:00'));
        $this->assertNotAnonymized($user);
        $this->assertSame([0, 1], $this->toldAndErased($this->sweepOn('2027-01-23 09:30:00')));
    }

    public function test_a_longer_notice_is_owed_to_whoever_was_already_told_of(): void
    {
        $user = $this->deactivated(on: '2019-05-01 09:00:00');
        $this->sweepOn('2026-12-24 09:30:00');
        $this->policy(FakeRetentionPolicy::defaults()->with(RetentionPeriodKey::InactivityNotice, 45));

        $this->assertNothingDone($this->sweepOn('2027-01-23 09:30:00'));
        $this->assertNotAnonymized($user);
        $this->assertSame([0, 1], $this->toldAndErased($this->sweepOn('2027-02-07 09:30:00')));
    }

    public function test_switched_off_it_does_nothing_and_on_again_everything_is_told_first(): void
    {
        $user = $this->deactivated();
        $this->sweepOn(self::TOLD);
        $this->policy(FakeRetentionPolicy::defaults()->disabled(RetentionPeriodKey::AccountInactivity));

        $this->assertNothingDone($this->sweepOn(self::ENDS));
        $this->assertNotAnonymized($user);

        $this->policy(FakeRetentionPolicy::defaults());
        $this->assertSame([1, 0], $this->toldAndErased($this->sweepOn('2028-03-11 10:00:00')));
        $this->assertNothingDone($this->sweepOn('2028-04-09 10:00:00'));
        $this->assertSame([0, 1], $this->toldAndErased($this->sweepOn('2028-04-10 10:00:00')));
    }

    public function test_switched_off_it_does_not_forget_who_was_kept(): void
    {
        $user = $this->deactivated();
        $this->sweepOn(self::TOLD);
        Carbon::setTestNow('2028-02-20 10:00:00');
        $this->assertTrue($this->service()->keep((string) $user->id));
        $this->policy(FakeRetentionPolicy::defaults()->disabled(RetentionPeriodKey::AccountInactivity));
        $this->sweepOn(self::ENDS);
        $this->policy(FakeRetentionPolicy::defaults());

        $this->assertNothingDone($this->sweepOn('2028-03-11 10:00:00'));
        $this->assertSame('2030-02-20', $this->keptUntil($user));
    }

    public function test_with_the_period_unreadable_it_does_nothing_and_forgets_nothing(): void
    {
        $user = $this->deactivated();
        $this->sweepOn(self::TOLD);
        $this->policy(FakeRetentionPolicy::failing());

        $this->assertNothingDone($this->sweepOn(self::ENDS));
        $this->assertNotAnonymized($user);
        $this->assertDatabaseCount('deactivated_accounts', 1);

        $this->policy(FakeRetentionPolicy::defaults());
        $this->assertSame([0, 1], $this->toldAndErased($this->sweepOn('2028-03-11 10:00:00')));
    }

    public function test_after_days_without_running_everything_still_gets_the_whole_notice(): void
    {
        $user = $this->deactivated();

        $this->assertSame([1, 0], $this->toldAndErased($this->sweepOn('2028-06-01 10:00:00')));
        $this->assertNothingDone($this->sweepOn('2028-06-30 10:00:00'));
        // Some days late once told is fine: the day named only passed
        $this->assertSame([0, 1], $this->toldAndErased($this->sweepOn('2028-07-06 10:00:00')));
        $this->assertAnonymized($user);
    }

    public function test_a_notice_whose_day_passed_long_ago_is_given_again(): void
    {
        $user = $this->deactivated();
        $this->sweepOn(self::TOLD);

        $this->assertSame([1, 0], $this->toldAndErased($this->sweepOn('2028-09-01 10:00:00')));
        $this->assertNotAnonymized($user);
        $this->assertCount(2, $this->mails);
        $this->assertSame([0, 1], $this->toldAndErased($this->sweepOn('2028-10-01 10:00:00')));
    }

    /**
     * @param  Closure(self): void  $break
     */
    #[DataProvider('noticesThatDoNotLeave')]
    public function test_a_notice_that_did_not_leave_does_not_count(Closure $break): void
    {
        $user = $this->deactivated();
        $break($this);

        $sweep = $this->sweepOn(self::TOLD);

        $this->assertSame([0, 1], [$sweep->told, $sweep->notTold]);
        $this->assertSame([], $this->mails);
        $this->assertDatabaseCount('deactivated_accounts', 0);
        // Otherwise it would be in the bell again every day
        $this->assertDatabaseCount('site_notifications', 0);
        $this->assertSame(0, $this->sweepOn(self::ENDS)->anonymized);
        $this->assertNotAnonymized($user);
    }

    /**
     * @return iterable<string, array{Closure(self): void}>
     */
    public static function noticesThatDoNotLeave(): iterable
    {
        yield 'the server refuses it' => [static fn (self $test) => $test->refuseMailTo(null)];
        yield 'mail is switched off' => [static fn (self $test) => $test->app->make(SettingsServiceInterface::class)->set('mail_enabled', '0')];
        yield 'mail is only written down' => [static fn (self $test) => config(['mail.default' => 'log'])];
        yield 'something stops it' => [static fn (self $test) => Event::listen(NotificationSending::class, static fn (NotificationSending $event): ?bool => $event->channel === 'mail' ? false : null)];
        yield 'nobody holds the permission' => [static function (self $test): void {
            $test->admin->roles()->detach();
        }];
        yield 'nobody wants to hear of it' => [static fn (self $test) => $test->wants(mail: false, bell: false)];
    }

    public function test_whoever_wants_it_only_in_the_bell_is_told_there(): void
    {
        $user = $this->deactivated();
        $this->wants(mail: false, bell: true);

        $this->assertSame([1, 0], $this->toldAndErased($this->sweepOn(self::TOLD)));
        $this->assertSame([], $this->mails);
        $this->assertDatabaseCount('site_notifications', 1);
        $this->assertSame([0, 1], $this->toldAndErased($this->sweepOn(self::ENDS)));
        $this->assertAnonymized($user);
    }

    public function test_one_administrator_told_is_enough(): void
    {
        $other = UserModel::factory()->admin()->create(['email' => 'other@example.org']);
        $this->deactivated();
        $this->refuseMailTo($other->email);

        $this->assertSame([1, 0], $this->toldAndErased($this->sweepOn(self::TOLD)));
        $this->assertCount(1, $this->mails);
        // The one whose mail failed still has it in the bell
        $this->assertSame(2, SiteNotificationModel::query()->count());
    }

    /** Also whoever has it in the bell besides: a person who wants these by mail is told by mail */
    #[DataProvider('bells')]
    public function test_a_notice_that_bounced_for_everybody_tells_nobody(bool $bell): void
    {
        $user = $this->deactivated();
        $this->wants(mail: true, bell: $bell);
        $this->sweepOn(self::TOLD);
        $this->bounce($this->admin);

        $this->assertNothingDone($this->sweepOn('2028-02-10 10:00:00'));
        $this->assertNotNull($this->notice($user)->undelivered_at);
        // What the mail log forgets is remembered
        EmailLogModel::query()->delete();

        // Not written to every day, but a week later, with the whole notice counted from the new one
        $this->assertNothingDone($this->sweepOn('2028-02-15 10:00:00'));
        $this->assertSame([1, 0], $this->toldAndErased($this->sweepOn('2028-02-16 10:00:00')));
        $this->assertNothingDone($this->sweepOn(self::ENDS));
        $this->assertNothingDone($this->sweepOn('2028-03-16 10:00:00'));
        $this->assertNotAnonymized($user);
        $this->assertSame([0, 1], $this->toldAndErased($this->sweepOn('2028-03-17 10:00:00')));
    }

    public function test_an_address_that_always_bounces_gets_one_notice_a_week_whatever_comes_due(): void
    {
        $user = $this->deactivated();
        for ($day = 11; $day <= 31; $day++) {
            $this->deactivated(on: "2026-03-{$day} 09:00:00");
        }

        for ($day = Carbon::parse(self::TOLD); $day->lt(Carbon::parse(self::TOLD)->addDays(21)); $day->addDay()) {
            $this->sweepOn($day->format('Y-m-d H:i:s'));
            EmailLogModel::query()->update(['status' => EmailStatus::Bounced]);
        }

        $this->assertCount(3, $this->mails);
        $this->assertNotAnonymized($user);
    }

    public function test_what_a_bounced_notice_named_waits_for_another_from_the_moment_it_is_found_out(): void
    {
        $this->deactivated();
        $this->sweepOn(self::TOLD);
        $this->assertSame(0, $this->service()->waitingForANotice()->accounts);
        $this->bounce($this->admin);
        $this->sweepOn('2028-02-10 10:00:00');

        // Long before its period is over, while there is time to put it right
        $this->assertSame(1, $this->service()->waitingForANotice()->accounts);
        // And whatever comes due meanwhile, which is not told of either
        $this->deactivated(on: '2026-03-11 09:00:00');
        $this->sweepOn('2028-02-11 10:00:00');
        $this->assertSame(2, $this->service()->waitingForANotice()->accounts);

        $this->assertSame([2, 0], $this->toldAndErased($this->sweepOn('2028-02-16 10:00:00')));
        $this->assertSame(0, $this->service()->waitingForANotice()->accounts);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function bells(): iterable
    {
        yield 'with the bell off' => [false];
        yield 'with the bell on' => [true];
    }

    /** Nobody who was not told makes up for the one whose mail bounced */
    public function test_only_whoever_was_told_counts_when_it_bounces(): void
    {
        $user = $this->deactivated();
        $muted = UserModel::factory()->admin()->create();
        $this->wants(mail: false, bell: false, who: $muted);
        $this->sweepOn(self::TOLD);
        $this->bounce($this->admin);
        // Appointed later, and the one it bounced for has another address now
        UserModel::factory()->admin()->create();
        $this->admin->update(['email' => 'new@example.org']);

        // Found out late: another one goes at once, and its whole term starts now
        $this->assertSame([1, 0], $this->toldAndErased($this->sweepOn(self::ENDS)));
        $this->assertNotAnonymized($user);
    }

    public function test_one_mail_that_did_not_bounce_is_enough(): void
    {
        $user = $this->deactivated();
        UserModel::factory()->admin()->create();
        $this->sweepOn(self::TOLD);
        $this->assertCount(2, $this->notice($user)->mails ?? []);
        $this->bounce($this->admin);

        $this->assertSame([0, 1], $this->toldAndErased($this->sweepOn(self::ENDS)));
    }

    public function test_a_notice_nobody_can_say_arrived_does_not_count(): void
    {
        $user = $this->deactivated();
        $this->sweepOn(self::TOLD);
        // The runs stopped, and the mail log was emptied before anybody looked
        EmailLogModel::query()->delete();

        // Found out late: another one goes at once, and its whole term starts now
        $this->assertSame([1, 0], $this->toldAndErased($this->sweepOn(self::ENDS)));
        $this->assertNotAnonymized($user);
        $this->assertNothingDone($this->sweepOn('2028-04-08 10:00:00'));
        $this->assertSame([0, 1], $this->toldAndErased($this->sweepOn('2028-04-09 10:00:00')));
    }

    /** Erased from the mail log, its row stays as sent, but no bounce finds it any more */
    public function test_a_notice_whose_mail_was_erased_from_the_log_does_not_count(): void
    {
        $user = $this->deactivated();
        $this->sweepOn(self::TOLD);
        $address = $this->admin->email;
        $messageId = (string) EmailLogModel::query()->where('recipient', $address)->sole()->message_id;
        $this->assertNotSame('', $messageId);

        $this->assertTrue($this->app->make(PersonalDataReaderInterface::class)->eraseFor(PersonalDataSubject::forEmail($address))->isRead());
        $this->app->make(EmailLogRepositoryInterface::class)->updateStatusByMessageId($messageId, EmailStatus::Bounced, [$address]);

        // Found out late: another one goes at once, and its whole term starts now
        $this->assertSame([1, 0], $this->toldAndErased($this->sweepOn(self::ENDS)));
        $this->assertNotAnonymized($user);
        $this->assertSame([0, 1], $this->toldAndErased($this->sweepOn('2028-04-09 10:00:00')));
    }

    public function test_once_some_days_pass_without_a_bounce_the_mail_log_is_not_needed(): void
    {
        $this->deactivated();
        $this->sweepOn(self::TOLD);
        $this->assertNothingDone($this->sweepOn('2028-02-12 10:00:00'));
        EmailLogModel::query()->delete();

        $this->assertSame([0, 1], $this->toldAndErased($this->sweepOn(self::ENDS)));
    }

    /** The provider answers while the other mails are still leaving: nothing of the notice is pending then */
    public function test_a_mail_is_in_the_log_for_good_as_soon_as_it_leaves(): void
    {
        $this->deactivated();
        $level = DB::transactionLevel();
        $levels = [];
        Event::listen(NotificationSent::class, static function () use (&$levels): void {
            $levels[] = DB::transactionLevel();
        });

        $this->sweepOn(self::TOLD);

        $this->assertSame([$level], array_values(array_unique($levels)));
    }

    public function test_a_run_cut_short_while_sending_counts_for_nothing_and_is_done_again(): void
    {
        $user = $this->deactivated();
        Carbon::setTestNow(self::TOLD);
        $cut = DeactivatedAccountNoticeModel::query()->create();
        DeactivatedAccountModel::query()->create(['user_id' => (string) $user->id, 'notice_id' => $cut->id, 'erases_at' => self::ENDS]);

        // Another run may still be sending it
        $this->assertNothingDone($this->sweepOn('2028-02-09 10:30:00'));
        $this->assertSame([1, 0], $this->toldAndErased($this->sweepOn('2028-02-10 10:00:00')));
        $this->assertNotSame($cut->id, $this->notice($user)->id);
        $this->assertDatabaseCount('deactivated_account_notices', 1);
        $this->assertNothingDone($this->sweepOn(self::ENDS));
        $this->assertSame([0, 1], $this->toldAndErased($this->sweepOn('2028-03-11 10:00:00')));
    }

    public function test_how_many_wait_for_a_notice_is_known(): void
    {
        $this->deactivated();
        // The next run has not come yet
        Carbon::setTestNow('2028-02-09 20:00:00');
        $this->assertSame(0, $this->service()->waitingForANotice()->accounts);
        $this->refuseMailTo(null);
        $this->sweepOn(self::ENDS);
        $this->assertSame(1, $this->service()->waitingForANotice()->accounts);

        foreach ([FakeRetentionPolicy::failing(), FakeRetentionPolicy::defaults()->disabled(RetentionPeriodKey::AccountInactivity)] as $policy) {
            $this->policy($policy);
            $this->assertSame(0, $this->service()->waitingForANotice()->accounts);
        }
    }

    /** While it lasts, the period waits: the bell does not make up for a mail that never leaves */
    #[DataProvider('pauses')]
    public function test_with_the_mails_paused_the_period_waits_until_the_notice_leaves(MailPauseDuration $duration, string $during, string $after): void
    {
        $user = $this->deactivated();
        Carbon::setTestNow('2028-02-09 09:00:00');
        $this->pause($this->admin, $duration);

        foreach ([self::TOLD, '2028-02-10 10:00:00', $during] as $day) {
            $sweep = $this->sweepOn($day);
            $this->assertSame([0, 1, 0], [$sweep->told, $sweep->notTold, $sweep->anonymized]);
        }
        // Nor does it pile up in the bell
        $this->assertDatabaseCount('site_notifications', 0);
        $this->assertDatabaseCount('deactivated_accounts', 0);
        $waiting = $this->service()->waitingForANotice();
        $this->assertSame([1, true], [$waiting->accounts, $waiting->mailPaused]);

        if ($duration === MailPauseDuration::Indefinite) {
            $this->app->make(MailPauseServiceInterface::class)->resume($this->admin);
        }

        // Told on the next run, and the whole notice counts from it
        $this->assertSame([1, 0], $this->toldAndErased($this->sweepOn($after)));
        $this->assertCount(1, $this->mails);
        $this->assertSame([0, false], [$this->service()->waitingForANotice()->accounts, $this->service()->waitingForANotice()->mailPaused]);
        $end = Carbon::parse($after)->addDays(30);
        $this->assertNothingDone($this->sweepOn($end->copy()->subDay()->format('Y-m-d H:i:s')));
        $this->assertNotAnonymized($user);
        $this->assertSame([0, 1], $this->toldAndErased($this->sweepOn($end->format('Y-m-d H:i:s'))));
    }

    /**
     * @return iterable<string, array{MailPauseDuration, string, string}>
     */
    public static function pauses(): iterable
    {
        yield 'until a day' => [MailPauseDuration::Week, '2028-02-16 10:00:00', '2028-02-17 10:00:00'];
        yield 'until it is resumed, long after the period ended' => [MailPauseDuration::Indefinite, '2028-05-01 10:00:00', '2028-05-02 10:00:00'];
    }

    public function test_whoever_chose_only_the_bell_is_told_there_also_with_the_mails_paused(): void
    {
        $user = $this->deactivated();
        $this->wants(mail: false, bell: true);
        Carbon::setTestNow('2028-02-09 09:00:00');
        $this->pause($this->admin, MailPauseDuration::Indefinite);

        $this->assertSame([1, 0], $this->toldAndErased($this->sweepOn(self::TOLD)));
        $this->assertDatabaseCount('site_notifications', 1);
        $this->assertSame([0, 1], $this->toldAndErased($this->sweepOn(self::ENDS)));
        $this->assertAnonymized($user);
    }

    public function test_with_one_of_two_administrators_paused_the_other_one_is_enough(): void
    {
        $user = $this->deactivated();
        $paused = UserModel::factory()->admin()->create();
        Carbon::setTestNow('2028-02-09 09:00:00');
        $this->pause($paused, MailPauseDuration::Indefinite);

        $this->assertSame([1, 0], $this->toldAndErased($this->sweepOn(self::TOLD)));
        $this->assertCount(1, $this->mails);
        // Once for the paused one too, in the bell
        $this->assertSame(1, SiteNotificationModel::query()->where('user_id', $paused->id)->count());
        // Only the mail that left counts
        $this->bounce($this->admin);
        $this->assertNothingDone($this->sweepOn('2028-02-10 10:00:00'));
        $this->assertNotNull($this->notice($user)->undelivered_at);
    }

    /** Somebody who turned everything off is not told, and must not have the paused one told every day */
    public function test_nobody_reached_leaves_nothing_in_anybody_s_bell(): void
    {
        $this->deactivated();
        $muted = UserModel::factory()->admin()->create();
        $this->wants(mail: false, bell: false, who: $muted);
        Carbon::setTestNow('2028-02-09 09:00:00');
        $this->pause($this->admin, MailPauseDuration::Indefinite);

        $this->assertSame(1, $this->sweepOn(self::TOLD)->notTold);
        $this->assertSame(1, $this->sweepOn('2028-02-10 10:00:00')->notTold);
        $this->assertDatabaseCount('site_notifications', 0);
        $this->assertTrue($this->service()->waitingForANotice()->mailPaused);
    }

    /**
     * @param  class-string  $repository
     */
    #[DataProvider('choicesThatCannotBeRead')]
    public function test_a_choice_that_cannot_be_read_tells_nobody(string $repository, string $method): void
    {
        $user = $this->deactivated();
        $broken = Mockery::mock($repository)->shouldIgnoreMissing();
        $broken->allows($method)->andThrow(new RuntimeException('unreadable'));
        $this->app->instance($repository, $broken);

        $this->assertSame(1, $this->sweepOn(self::TOLD)->notTold);
        $this->assertSame([], $this->mails);
        $this->assertDatabaseCount('site_notifications', 0);
        $this->assertNotAnonymized($user);
        $waiting = $this->service()->waitingForANotice();
        $this->assertFalse($waiting->mailPaused);
    }

    /** A bell that cannot be read is shown, but whether they wanted it is not known: they may never look at it */
    public function test_a_bell_choice_that_cannot_be_read_tells_nobody(): void
    {
        $user = $this->deactivated();
        $this->wants(mail: false, bell: false);
        $broken = Mockery::mock(SiteNotificationPreferenceRepositoryInterface::class);
        $broken->allows('disabledFor')->andThrow(new RuntimeException('unreadable'));
        $this->app->instance(SiteNotificationPreferenceRepositoryInterface::class, $broken);
        $this->app->forgetInstance(SiteNotificationPreferenceServiceInterface::class);

        $this->assertSame(1, $this->sweepOn(self::TOLD)->notTold);
        $this->assertDatabaseCount('site_notifications', 0);
        $this->assertSame(1, $this->sweepOn(self::ENDS)->notTold);
        $this->assertNotAnonymized($user);
        $waiting = $this->service()->waitingForANotice();
        $this->assertSame([1, false], [$waiting->accounts, $waiting->mailPaused]);
    }

    /**
     * @return iterable<string, array{class-string, string}>
     */
    public static function choicesThatCannotBeRead(): iterable
    {
        yield 'the preference' => [MailPreferenceRepositoryInterface::class, 'choicesFor'];
        yield 'the pause' => [MailPauseRepositoryInterface::class, 'find'];
    }

    public function test_kept_its_period_starts_again_and_it_stays_deactivated(): void
    {
        $user = $this->deactivated();
        $this->assertSame('2028-03-10', $this->keptUntil($user));
        $this->sweepOn(self::TOLD);
        Carbon::setTestNow('2028-02-20 10:00:00');

        $this->assertTrue($this->service()->keep((string) $user->id));

        $this->assertSoftDeleted($user);
        $this->assertSame('2030-02-20', $this->keptUntil($user));
        $this->assertNothingDone($this->sweepOn(self::ENDS));
        $this->assertNothingDone($this->sweepOn('2030-01-20 10:00:00'));
        $this->assertSame([1, 0], $this->toldAndErased($this->sweepOn('2030-01-21 10:00:00')));
        $this->assertSame([0, 1], $this->toldAndErased($this->sweepOn('2030-02-20 10:00:00')));
        $this->assertAnonymized($user);
    }

    /**
     * @param  Closure(UserModel): void  $change
     */
    #[DataProvider('accountsThatAreNotForThisRun')]
    public function test_only_accounts_the_administration_deactivated_are_kept(Closure $change): void
    {
        $user = $this->deactivated();
        $change($user);

        $this->assertFalse($this->service()->keep((string) $user->id));
        $this->assertDatabaseCount('deactivated_accounts', 0);
        $this->assertSame([], $this->service()->keptUntilAmong([(string) $user->id]));
    }

    public function test_nobody_is_kept_while_impersonating_nor_by_an_id_that_is_none(): void
    {
        $user = $this->deactivated();
        $this->assertFalse($this->service()->keep('not-an-id'));
        $context = Mockery::mock(ImpersonationContextInterface::class);
        $context->allows('isActive')->andReturnTrue();
        $this->app->instance(ImpersonationContextInterface::class, $context);

        $this->assertFalse($this->service()->keep((string) $user->id));
        $this->assertDatabaseCount('deactivated_accounts', 0);
    }

    public function test_until_when_an_account_is_kept_is_never_before_the_whole_notice(): void
    {
        $old = $this->deactivated(on: '2019-05-01 09:00:00');
        Carbon::setTestNow('2026-12-24 09:30:00');
        $this->assertSame('2027-01-23', $this->keptUntil($old));
        $this->assertSame('2028-12-24', $this->service()->keptUntilFromNow()?->format('Y-m-d'));

        $this->sweepOn('2026-12-24 09:30:00');
        Carbon::setTestNow('2027-01-10 09:30:00');
        $this->assertSame('2027-01-23', $this->keptUntil($old));

        foreach ([FakeRetentionPolicy::failing(), FakeRetentionPolicy::defaults()->disabled(RetentionPeriodKey::AccountInactivity)] as $policy) {
            $this->policy($policy);
            $this->assertSame([], $this->service()->keptUntilAmong([(string) $old->id]));
            $this->assertNull($this->service()->keptUntilFromNow());
        }
    }

    public function test_one_that_fails_waits_for_the_next_run_and_stops_nobody(): void
    {
        app()->setLocale('es');
        $log = Log::spy();
        $broken = $this->deactivated();
        $fine = $this->deactivated();
        $failing = collect([(string) $broken->id]);
        $this->offerPersonalData($this->app->make(AccountPersonalDataSource::class), new FakePersonalDataSource('forum.posts', erase: static function (PersonalDataSubject $subject) use ($failing): PersonalDataErasureDTO {
            if ($failing->contains((string) $subject->userId())) {
                throw new RuntimeException('Ana Prueba is broken');
            }

            return PersonalDataErasureDTO::erased();
        }));
        $this->sweepOn(self::TOLD);

        $sweep = $this->sweepOn(self::ENDS);

        $this->assertSame([1, 1, ['forum.posts']], [$sweep->anonymized, $sweep->failed, $sweep->failedSources]);
        $this->assertAnonymized($fine);
        $this->assertNotAnonymized($broken);
        $this->assertCount(2, $this->mails);
        $this->assertStringContainsString('forum.posts', implode(' ', array_map(strval(...), $this->mails[1]->toMail($this->admin)->introLines)));
        $log->shouldHaveReceived('error')->withArgs(static fn (string $message, array $context = []): bool => $context === [
            'user_id' => (string) $broken->id, 'reason' => 'deactivated', 'sources' => ['forum.posts'],
        ])->once();

        $failing->pop();
        $this->assertSame([0, 1], $this->toldAndErased($this->sweepOn('2028-03-11 10:00:00')));
        $this->assertAnonymized($broken);
    }

    public function test_failures_are_told_even_when_what_is_about_to_go_could_not_be(): void
    {
        $broken = $this->deactivated();
        $this->offerPersonalData($this->app->make(AccountPersonalDataSource::class), new FakePersonalDataSource('forum.posts', erase: static function (): never {
            throw new RuntimeException('broken');
        }));
        $this->sweepOn(self::TOLD);
        $this->deactivated(on: '2026-03-25 09:00:00');
        $this->refuseMailTo(null);

        $sweep = $this->sweepOn(self::ENDS);

        $this->assertSame([0, 1, 1], [$sweep->told, $sweep->notTold, $sweep->failed]);
        $this->assertNotAnonymized($broken);
        $last = SiteNotificationModel::query()->orderByDesc('sort_key')->firstOrFail();
        $this->assertStringContainsString('forum.posts', (string) $last->body);
        $this->assertSame(2, SiteNotificationModel::query()->count());
        $this->assertDatabaseCount('deactivated_accounts', 1);
    }

    public function test_modules_that_would_not_follow_are_named_before_and_after(): void
    {
        app()->setLocale('es');
        $this->deactivated();
        $this->withInactiveModules(['newsletter'], ['Sorteos']);

        $this->sweepOn(self::TOLD);
        $before = implode(' ', array_map(strval(...), $this->mails[0]->toMail($this->admin)->introLines));
        $this->assertStringContainsString('newsletter', strtolower($before));
        $this->assertStringContainsString('Sorteos', $before);

        $this->sweepOn(self::ENDS);
        $after = implode(' ', array_map(strval(...), $this->mails[1]->toMail($this->admin)->introLines));
        $this->assertStringContainsString('newsletter', strtolower($after));
    }

    public function test_what_somebody_has_to_review_is_told_with_numbers_only(): void
    {
        app()->setLocale('es');
        $this->deactivated();
        $this->deactivated();
        $this->withInactiveModules([]);
        $this->offerPersonalData(
            $this->app->make(AccountPersonalDataSource::class),
            new FakePersonalDataSource('contacts.people', erase: static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::needsReview(Carbon::now()->addMonth(), 'Hay dos fichas de Ana Prueba'), label: 'Personas de contacto'),
        );
        $this->sweepOn(self::TOLD);

        $this->assertSame([0, 2], $this->toldAndErased($this->sweepOn(self::ENDS)));

        $this->assertCount(2, $this->mails);
        $mail = $this->mails[1]->toMail($this->admin);
        $after = implode(' ', array_map(strval(...), $mail->introLines));
        $this->assertStringContainsString('Se han borrado los datos de 2 cuentas desactivadas, salvo en algunos módulos.', $after);
        $this->assertStringContainsString('Personas de contacto (2 cuentas)', $after);
        $this->assertStringNotContainsString('Ana', $after);
        $this->assertSame(PersonalDataPage::getUrl(), $mail->actionUrl);
        $this->assertStringContainsString('Personas de contacto (2 cuentas)', (string) SiteNotificationModel::query()->orderByDesc('sort_key')->firstOrFail()->body);
    }

    /** core#1381 */
    public function test_what_was_erased_but_for_a_part_is_never_told_as_untouched(): void
    {
        app()->setLocale('es');
        $this->deactivated();
        $this->withInactiveModules([]);
        $this->offerPersonalData(
            $this->app->make(AccountPersonalDataSource::class),
            new FakePersonalDataSource('contacts.people', erase: static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::needsReview(Carbon::now()->addMonth(), 'No se sabe', restErased: true), label: 'Personas de contacto'),
        );
        $this->sweepOn(self::TOLD);
        $this->sweepOn(self::ENDS);

        $mail = $this->mails[1]->toMail($this->admin);
        $told = implode(' ', array_map(strval(...), $mail->introLines));
        $this->assertStringContainsString('Aquí se ha borrado todo menos una parte que hay que revisar: Personas de contacto (1 cuenta).', $told);
        $this->assertStringNotContainsString('nadie ha tocado', $told);
        $this->assertSame(PersonalDataPage::getUrl(), $mail->actionUrl);
    }

    /** There is nothing to put right on the modules page, unless a module is what failed */
    #[DataProvider('failuresNextToSomethingToReview')]
    public function test_the_button_leads_to_the_modules_only_when_one_has_to_be_put_right(Throwable $failure, bool $modules): void
    {
        $broken = $this->deactivated();
        $this->deactivated();
        $this->withInactiveModules([]);
        $this->offerPersonalData(
            $this->app->make(AccountPersonalDataSource::class),
            new FakePersonalDataSource('contacts.people', erase: static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::needsReview(Carbon::now()->addMonth(), 'No se sabe'), label: 'Personas de contacto'),
        );
        $users = $this->app->make(UserServiceInterface::class);
        $failing = Mockery::mock(UserServiceInterface::class);
        $failing->allows('anonymize')->andReturnUsing(static fn (string $userId): AnonymizationResultDTO => $userId === (string) $broken->id ? throw $failure : $users->anonymize($userId));
        $this->app->instance(UserServiceInterface::class, $failing);
        $this->sweepOn(self::TOLD);

        $sweep = $this->sweepOn(self::ENDS);

        $this->assertSame([1, 1], [$sweep->anonymized, $sweep->failed]);
        $this->assertSame($modules ? ModulesPage::getUrl() : PersonalDataPage::getUrl(), $this->mails[1]->toMail($this->admin)->actionUrl);
    }

    /**
     * @return iterable<string, array{Throwable, bool}>
     */
    public static function failuresNextToSomethingToReview(): iterable
    {
        yield 'something else failed' => [new RuntimeException('down'), false];
        yield 'a module failed' => [PersonalDataErasureFailedException::forSources(['forum.posts']), true];
    }

    /** Together with the accounts about to go, when both come on the same day */
    public function test_what_is_to_review_goes_in_the_same_notice_as_the_ones_about_to_go(): void
    {
        app()->setLocale('es');
        $this->deactivated();
        $this->deactivated(on: '2026-04-05 09:00:00');
        $this->withInactiveModules([]);
        $this->offerPersonalData(
            $this->app->make(AccountPersonalDataSource::class),
            new FakePersonalDataSource('contacts.people', erase: static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::needsReview(Carbon::now()->addMonth(), 'No se sabe'), label: 'Personas de contacto'),
        );
        $this->sweepOn(self::TOLD);

        $this->assertSame([1, 1], $this->toldAndErased($this->sweepOn(self::ENDS)));

        $this->assertCount(2, $this->mails);
        $told = implode(' ', array_map(strval(...), $this->mails[1]->toMail($this->admin)->introLines));
        $this->assertStringContainsString('Hay una cuenta desactivada hace mucho tiempo', $told);
        $this->assertStringContainsString('Personas de contacto (1 cuenta)', $told);
    }

    public function test_two_runs_at_once_tell_and_anonymize_once(): void
    {
        $user = $this->deactivated();
        $second = null;
        // The second run comes between the first one having sent the notice and going on
        Event::listen(NotificationSent::class, function () use (&$second): void {
            $second ??= $this->service()->sweep();
        });

        $this->assertSame([1, 0], $this->toldAndErased($this->sweepOn(self::TOLD)));
        $this->assertInstanceOf(DeactivatedAccountsSweepDTO::class, $second);
        $this->assertNothingDone($second);
        $this->assertCount(1, $this->mails);
        $this->assertNotAnonymized($user);
    }

    public function test_many_accounts_go_in_one_notice(): void
    {
        $users = [];
        for ($i = 0; $i < 130; $i++) {
            $users[] = [
                'id' => (string) Str::uuid7(), 'name' => 'x', 'email' => "gone{$i}@example.org", 'password' => 'x',
                'created_at' => self::DEACTIVATED, 'updated_at' => self::DEACTIVATED, 'deleted_at' => self::DEACTIVATED,
            ];
        }
        DB::table('users')->insert($users);

        $this->assertSame([130, 0], $this->toldAndErased($this->sweepOn(self::TOLD)));
        $this->assertCount(1, $this->mails);
    }

    public function test_the_command_says_how_many(): void
    {
        $this->deactivated();
        Carbon::setTestNow(self::TOLD);

        $this->artisanCommand('accounts:sweep-deactivated')
            ->expectsOutput('Told of: 1, not told of: 0, anonymized: 0, failed: 0')
            ->assertSuccessful();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function deactivated(array $attributes = [], string $on = self::DEACTIVATED): UserModel
    {
        $user = UserModel::factory()->create($attributes);
        DB::table('users')->where('id', $user->id)->update(['deleted_at' => $on, 'created_at' => '2019-01-01 10:00:00']);

        return UserModel::query()->withTrashed()->findOrFail($user->id);
    }

    private function wants(bool $mail, bool $bell, ?UserModel $who = null): void
    {
        $who ??= $this->admin;
        $this->app->make(MailPreferenceServiceInterface::class)->update($who, [CoreMailCategories::ACCOUNT_DELETIONS => $mail]);
        $this->app->make(SiteNotificationPreferenceServiceInterface::class)->update($who, [CoreMailCategories::ACCOUNT_DELETIONS => $bell]);
    }

    private function pause(UserModel $who, MailPauseDuration $duration): void
    {
        $this->app->make(MailPauseServiceInterface::class)->pause($who, $duration);
    }

    private function bounce(UserModel $user): void
    {
        EmailLogModel::query()->where('recipient', $user->email)->update(['status' => EmailStatus::Bounced]);
        $this->assertTrue(EmailLogModel::query()->where('recipient', $user->email)->exists());
    }

    /**
     * @param  string|null  $address  null refuses every mail
     */
    private function refuseMailTo(?string $address): void
    {
        config(['mail.default' => 'refusing', 'mail.mailers.refusing' => ['transport' => 'refusing']]);
        Mail::purge('refusing');
        Mail::extend('refusing', static fn (): AbstractTransport => new class($address) extends AbstractTransport
        {
            public function __construct(private readonly ?string $address)
            {
                parent::__construct();
            }

            protected function doSend(SentMessage $message): void
            {
                foreach ($message->getEnvelope()->getRecipients() as $recipient) {
                    if ($this->address === null || $recipient->getAddress() === $this->address) {
                        throw new TransportException($recipient->getAddress().' was refused');
                    }
                }
            }

            public function __toString(): string
            {
                return 'refusing';
            }
        });
    }

    private function policy(FakeRetentionPolicy $policy): void
    {
        $this->app->instance(RetentionPolicyInterface::class, $policy);
    }

    private function service(): DeactivatedAccountsInterface
    {
        return $this->app->make(DeactivatedAccountsInterface::class);
    }

    private function sweepOn(string $now): DeactivatedAccountsSweepDTO
    {
        Carbon::setTestNow($now);

        return $this->service()->sweep();
    }

    private function row(UserModel $user): DeactivatedAccountModel
    {
        return DeactivatedAccountModel::query()->findOrFail($user->id);
    }

    private function notice(UserModel $user): DeactivatedAccountNoticeModel
    {
        $notice = $this->row($user)->notice;
        $this->assertInstanceOf(DeactivatedAccountNoticeModel::class, $notice);

        return $notice;
    }

    private function keptUntil(UserModel $user): ?string
    {
        return ($this->service()->keptUntilAmong([(string) $user->id])[(string) $user->id] ?? null)?->format('Y-m-d');
    }

    /**
     * @return array{int, int}
     */
    private function toldAndErased(DeactivatedAccountsSweepDTO $sweep): array
    {
        $this->assertSame([0, 0], [$sweep->notTold, $sweep->failed]);

        return [$sweep->told, $sweep->anonymized];
    }

    private function assertNothingDone(DeactivatedAccountsSweepDTO $sweep): void
    {
        $this->assertEquals(new DeactivatedAccountsSweepDTO, $sweep);
    }

    private function assertAnonymized(UserModel $user): void
    {
        $this->assertNotNull(DB::table('users')->where('id', $user->id)->value('anonymized_at'));
        $this->assertStringStartsWith('anonymized_', (string) DB::table('users')->where('id', $user->id)->value('email'));
    }

    private function assertNotAnonymized(UserModel $user): void
    {
        $this->assertNull(DB::table('users')->where('id', $user->id)->value('anonymized_at'));
    }
}
