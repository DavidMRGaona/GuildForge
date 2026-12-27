<?php

declare(strict_types=1);

namespace Tests\Feature\AccountDeletion;

use App\Application\AccountDeletion\DTOs\InactiveAccountsSweepDTO;
use App\Application\AccountDeletion\Services\AccountDeletionInterface;
use App\Application\AccountDeletion\Services\InactiveAccountsInterface;
use App\Application\Authorization\Services\AssociationMemberHistoryInterface;
use App\Application\Authorization\Services\AssociationMembersAmongInterface;
use App\Application\Authorization\Services\MembersRegisterMemoryInterface;
use App\Application\Mail\Services\EmailQuotaServiceInterface;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\Services\PersonalDataReaderInterface;
use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\AccountDeletion\AccountDeletionRules;
use App\Domain\AccountDeletion\Enums\AccountDeletionReason;
use App\Domain\AccountDeletion\Enums\AccountDeletionRefusal;
use App\Domain\AccountDeletion\Exceptions\AccountDeletionRefusedException;
use App\Domain\Authorization\Enums\MemberHistoryGap;
use App\Domain\Authorization\ValueObjects\MembershipDay;
use App\Domain\Mail\Enums\EmailStatus;
use App\Domain\Mail\Repositories\EmailLogRepositoryInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Infrastructure\AccountDeletion\AccountUse;
use App\Infrastructure\Authorization\Services\MembersRegisterMemory;
use App\Infrastructure\Persistence\Eloquent\Models\AccountDeletionModel;
use App\Infrastructure\Persistence\Eloquent\Models\AccountInactivityNoticeModel;
use App\Infrastructure\Persistence\Eloquent\Models\EmailLogModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\SettingModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\Sources\AccountPersonalDataSource;
use App\Notifications\AccountDeletion\AccountDeletionRequestedNotification;
use App\Notifications\AccountDeletion\AccountInactivityNotification;
use App\Notifications\AccountDeletion\DeletionsBlockedNotification;
use App\Notifications\AccountDeletion\InactiveAccountsNotification;
use App\Notifications\AccountDeletion\ModulesToBeLeftOutNotification;
use Closure;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\Support\Authorization\FakeAssociationMemberHistory;
use Tests\Support\Authorization\FakeRegisterMember;
use Tests\Support\Authorization\FakesAssociationMemberHistoryProvider;
use Tests\Support\PersonalData\FakePersonalDataSource;
use Tests\Support\PersonalData\OffersPersonalDataSources;
use Tests\Support\Privacy\FakeRetentionPolicy;
use Tests\TestCase;

/**
 * The daily run over the accounts nobody uses (core#1060). Mails really go to the `array` mailer: whether
 * a warning counts depends on whether it left. The periods: 2 years, warned 30 days before.
 */
final class InactiveAccountsTest extends TestCase
{
    use FakesAssociationMemberHistoryProvider;
    use LazilyRefreshDatabase;
    use OffersPersonalDataSources;

    private const string LAST_USE = '2026-03-10 09:00:00';

    /** 30 days before 2028-03-10 */
    private const string WARNED = '2028-02-09 10:00:00';

    private const string LEAVES = '2028-03-10 10:00:00';

    /** @var list<array{string, object, object}> class, notification and who it was for */
    private array $sent = [];

    private UserModel $admin;

    protected function setUp(): void
    {
        parent::setUp();

        // The migrations first, under the real clock: some stamp the time, which later test classes compare with now
        DB::table('users')->exists();
        Carbon::setTestNow('2026-01-01 10:00:00');
        $this->admin = UserModel::factory()->admin()->create();
        $this->app->make(AccountUse::class)->startCounting();
        Event::listen(NotificationSent::class, function (NotificationSent $event): void {
            if ($event->channel === 'mail' && $event->response !== null) {
                $this->sent[] = [$event->notification::class, $event->notification, $event->notifiable];
            }
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_an_unused_account_is_warned_and_deactivated_when_its_period_ends(): void
    {
        app()->setLocale('es');
        $user = $this->unused();

        $this->assertSame(0, $this->sweepOn('2028-02-08 10:00:00')->warned);
        $this->assertSame(1, $this->sweepOn(self::WARNED)->warned);

        $mail = $this->mailsTo($user, AccountInactivityNotification::class)[0]->toMail($user);
        $this->assertStringStartsWith('Inicia sesión para conservar tu cuenta en ', $mail->subject);
        $this->assertStringContainsString('inicia sesión antes del 10/03/2028', implode(' ', array_map(strval(...), $mail->introLines)));
        $this->assertSame(route('login'), $mail->actionUrl);
        $this->assertNotSoftDeleted($user);

        // Idempotent: nobody is warned twice, nor leaves before the day
        $this->assertEquals(new InactiveAccountsSweepDTO, $this->sweepOn('2028-02-09 11:00:00'));
        $this->assertEquals(new InactiveAccountsSweepDTO, $this->sweepOn('2028-03-09 10:00:00'));

        $this->assertSame(1, $this->sweepOn(self::LEAVES)->deactivated);
        $this->assertSoftDeleted($user);
        $deletion = AccountDeletionModel::query()->sole();
        $this->assertSame(AccountDeletionReason::Inactivity, $deletion->reason);
        $this->assertSame('2028-03-24', $deletion->due_at->format('Y-m-d'));
        $this->assertCount(1, $this->mailsTo($user, AccountDeletionRequestedNotification::class));
        $this->assertDatabaseCount('account_inactivity_notices', 0);

        $this->assertEquals(new InactiveAccountsSweepDTO, $this->sweepOn('2028-03-11 10:00:00'));
    }

    /** The period counts from the last use, never from the warning (core#1142) */
    public function test_a_shorter_notice_brings_nobody_forward(): void
    {
        $user = $this->unused();
        $this->policy(FakeRetentionPolicy::defaults()->with(RetentionPeriodKey::InactivityNotice, 7));

        // 7 days after when 30 would have warned, and nobody has even been warned
        $this->assertEquals(new InactiveAccountsSweepDTO, $this->sweepOn('2028-02-20 10:00:00'));
        $this->assertSame(1, $this->sweepOn('2028-03-03 10:00:00')->warned);
        $this->assertSame(0, $this->sweepOn('2028-03-09 10:00:00')->deactivated);
        $this->assertSame(1, $this->sweepOn(self::LEAVES)->deactivated);
        $this->assertSoftDeleted($user);
    }

    public function test_a_notice_shortened_after_the_warning_keeps_the_day_told(): void
    {
        $user = $this->unused();
        $this->sweepOn(self::WARNED);
        $this->policy(FakeRetentionPolicy::defaults()->with(RetentionPeriodKey::InactivityNotice, 7));

        $this->assertSame(0, $this->sweepOn('2028-02-17 10:00:00')->deactivated);
        $this->assertSame(0, $this->sweepOn('2028-03-09 10:00:00')->deactivated);
        $this->assertNotSoftDeleted($user);
    }

    public function test_a_shorter_period_deactivates_nobody_without_the_whole_notice(): void
    {
        $user = $this->unused();
        $this->policy(FakeRetentionPolicy::defaults()->with(RetentionPeriodKey::AccountInactivity, 1));

        $sweep = $this->sweepOn('2027-12-01 10:00:00');

        $this->assertSame([1, 0], [$sweep->warned, $sweep->deactivated]);
        $this->assertSame('2027-12-31', AccountInactivityNoticeModel::query()->sole()->leaves_at->format('Y-m-d'));
        $this->assertSame(0, $this->sweepOn('2027-12-30 10:00:00')->deactivated);
        $this->assertSame(1, $this->sweepOn('2027-12-31 10:00:00')->deactivated);
        $this->assertSoftDeleted($user);
    }

    public function test_after_days_without_running_everybody_still_gets_the_whole_notice(): void
    {
        $user = $this->unused();

        // The first run comes when the period is long over
        $this->assertSame([1, 0], [($sweep = $this->sweepOn('2028-06-01 10:00:00'))->warned, $sweep->deactivated]);
        $this->assertSame(0, $this->sweepOn('2028-06-30 10:00:00')->deactivated);

        // Some days late once warned is fine: the day told only passed
        $this->assertSame(1, $this->sweepOn('2028-07-06 10:00:00')->deactivated);
        $this->assertSoftDeleted($user);
    }

    public function test_a_warning_whose_day_passed_long_ago_is_sent_again(): void
    {
        $user = $this->unused();
        $this->sweepOn(self::WARNED);

        $sweep = $this->sweepOn('2028-09-01 10:00:00');

        $this->assertSame([1, 0], [$sweep->warned, $sweep->deactivated]);
        $this->assertCount(2, $this->mailsTo($user, AccountInactivityNotification::class));
        $this->assertSame(1, $this->sweepOn('2028-10-01 10:00:00')->deactivated);
    }

    public function test_switched_off_it_does_nothing_and_on_again_everybody_is_warned_first(): void
    {
        $user = $this->unused();
        $this->sweepOn(self::WARNED);
        $this->policy(FakeRetentionPolicy::defaults()->disabled(RetentionPeriodKey::AccountInactivity));

        $this->assertEquals(new InactiveAccountsSweepDTO, $this->sweepOn(self::LEAVES));
        $this->assertNotSoftDeleted($user);

        $this->policy(FakeRetentionPolicy::defaults());
        $sweep = $this->sweepOn('2028-03-11 10:00:00');
        $this->assertSame([1, 0], [$sweep->warned, $sweep->deactivated]);
        $this->assertSame(0, $this->sweepOn('2028-04-09 10:00:00')->deactivated);
        $this->assertSame(1, $this->sweepOn('2028-04-10 10:00:00')->deactivated);
    }

    public function test_with_the_period_unreadable_it_does_nothing_and_forgets_nothing(): void
    {
        $user = $this->unused();
        $this->sweepOn(self::WARNED);
        $this->policy(FakeRetentionPolicy::failing());

        $this->assertEquals(new InactiveAccountsSweepDTO, $this->sweepOn(self::LEAVES));
        $this->assertNotSoftDeleted($user);
        $this->assertDatabaseCount('account_inactivity_notices', 1);

        $this->policy(FakeRetentionPolicy::defaults());
        $this->assertSame(1, $this->sweepOn('2028-03-11 10:00:00')->deactivated);
    }

    public function test_while_nobody_can_sign_in_nobody_is_warned_nor_deactivated(): void
    {
        $user = $this->unused();
        $this->sweepOn(self::WARNED);
        $this->app->make(SettingsServiceInterface::class)->set('auth_login_enabled', '0');

        $this->assertEquals(new InactiveAccountsSweepDTO, $this->sweepOn(self::LEAVES));

        $this->app->make(SettingsServiceInterface::class)->set('auth_login_enabled', '1');
        $this->assertSame([1, 0], [($sweep = $this->sweepOn('2028-03-11 10:00:00'))->warned, $sweep->deactivated]);
        $this->assertNotSoftDeleted($user);
    }

    /**
     * @param  Closure(self): void  $break
     */
    #[DataProvider('warningsThatDoNotLeave')]
    public function test_a_warning_that_did_not_leave_does_not_count(Closure $break, int $notWarned): void
    {
        $user = $this->unused();
        $break($this);

        $sweep = $this->sweepOn(self::WARNED);

        $this->assertSame([0, $notWarned], [$sweep->warned, $sweep->notWarned]);
        $this->assertDatabaseCount('account_inactivity_notices', 0);
        $this->assertSame(0, $this->sweepOn(self::LEAVES)->deactivated);
        $this->assertNotSoftDeleted($user);
    }

    /**
     * @return iterable<string, array{Closure(self): void, int}>
     */
    public static function warningsThatDoNotLeave(): iterable
    {
        yield 'mail switched off' => [static function (self $test): void {
            $test->app->make(SettingsServiceInterface::class)->set('mail_enabled', '0');
        }, 0];
        yield 'a mailer that only writes them down' => [static function (): void {
            config(['mail.default' => 'log']);
        }, 0];
        yield 'the transport fails' => [static fn (self $test) => $test->refuseMailTo(null), 1];
        yield 'stopped without an error by the mailer' => [static function (self $test): void {
            // The limit is reached by another mail right after it was asked
            $quota = Mockery::mock(EmailQuotaServiceInterface::class);
            $quota->allows('canSendEmail')->andReturn(true, true, false);
            $test->app->instance(EmailQuotaServiceInterface::class, $quota);
        }, 1];
        yield 'stopped before the mailer' => [static function (): void {
            Event::listen(NotificationSending::class, static fn (NotificationSending $event): ?bool => $event->notification instanceof AccountInactivityNotification ? false : null);
        }, 1];
    }

    public function test_when_the_warning_bounces_the_account_stays_and_is_warned_again_later(): void
    {
        $user = $this->unused();
        $this->sweepOn(self::WARNED);
        EmailLogModel::query()->where('recipient', $user->email)->update(['status' => EmailStatus::Bounced]);

        $this->assertSame(1, $this->sweepOn('2028-02-10 10:00:00')->unreachable);
        $this->assertSame(1, $this->notices()[0]->unreachable);

        // Found out at once: by the day it was told, the mail log may have forgotten it
        EmailLogModel::query()->delete();
        $this->assertEquals(new InactiveAccountsSweepDTO, $this->sweepOn(self::LEAVES));
        $this->assertNotSoftDeleted($user);

        // Told once, and the address is left in peace for a while
        $this->assertEquals(new InactiveAccountsSweepDTO, $this->sweepOn('2028-03-11 10:00:00'));
        $this->assertCount(1, $this->notices());
        $again = $this->sweepOn('2028-04-11 10:00:00');
        $this->assertSame([1, 0], [$again->warned, $again->deactivated]);
    }

    /** A bounce that comes back at once finds the mail in the log: nothing of the warning is pending while it is sent */
    public function test_the_warning_is_written_down_and_in_the_mail_log_for_good_as_soon_as_it_leaves(): void
    {
        $user = $this->unused();
        $level = DB::transactionLevel();
        $seen = [];
        Event::listen(NotificationSent::class, static function () use (&$seen, $user): void {
            $notice = AccountInactivityNoticeModel::query()->find($user->id);
            $seen[] = [DB::transactionLevel(), $notice instanceof AccountInactivityNoticeModel, $notice?->sent_at];
        });

        $this->sweepOn(self::WARNED);

        $this->assertSame([[$level, true, null]], $seen);
        $notice = AccountInactivityNoticeModel::query()->sole();
        $this->assertNotNull($notice->sent_at);
        $this->assertSame(EmailLogModel::query()->where('recipient', $user->email)->sole()->id, $notice->mail_id);
    }

    public function test_a_warning_that_bounces_while_the_run_goes_on_does_not_count(): void
    {
        $user = $this->unused();
        Event::listen(NotificationSent::class, static function () use ($user): void {
            EmailLogModel::query()->where('recipient', $user->email)->update(['status' => EmailStatus::Bounced]);
        });

        $this->assertSame(1, $this->sweepOn(self::WARNED)->warned);

        $this->assertSame([0, 1], [($sweep = $this->sweepOn(self::LEAVES))->deactivated, $sweep->unreachable]);
        $this->assertNotSoftDeleted($user);
    }

    /**
     * @param  Closure(self): void  $lose
     */
    #[DataProvider('waysToLoseTheMail')]
    public function test_a_warning_nobody_can_say_arrived_does_not_count(Closure $lose): void
    {
        $user = $this->unused();
        $lose($this);

        // Found out late: the account stays, the administration is told once, and it is warned again later
        $this->assertSame([0, 1], [($sweep = $this->sweepOn(self::LEAVES))->deactivated, $sweep->unreachable]);
        $this->assertNotSoftDeleted($user);
        $this->assertCount(1, $this->notices());
        $this->assertEquals(new InactiveAccountsSweepDTO, $this->sweepOn('2028-03-11 10:00:00'));

        $this->assertSame([1, 0], [($again = $this->sweepOn('2028-04-11 10:00:00'))->warned, $again->deactivated]);
        $this->assertSame(0, $this->sweepOn('2028-05-10 10:00:00')->deactivated);
        $this->assertSame(1, $this->sweepOn('2028-05-11 10:00:00')->deactivated);
    }

    /**
     * @return iterable<string, array{Closure(self): void}>
     */
    public static function waysToLoseTheMail(): iterable
    {
        yield 'the mail log was emptied before anybody looked' => [static function (self $test): void {
            $test->sweepOn(self::WARNED);
            EmailLogModel::query()->delete();
        }];
        yield 'it could not be written down in the mail log' => [static function (self $test): void {
            EmailLogModel::saving(static function (): void {
                throw new RuntimeException('down');
            });
            $test->assertSame(1, $test->sweepOn(self::WARNED)->warned);
            EmailLogModel::flushEventListeners();
        }];
    }

    /** Erased from the mail log, its row stays as sent, but no bounce finds it any more */
    public function test_a_warning_whose_mail_was_erased_from_the_log_does_not_count(): void
    {
        $user = $this->unused(['email' => 'ana@example.org', 'email_verified_at' => null]);
        $this->sweepOn(self::WARNED);
        $messageId = (string) EmailLogModel::query()->where('recipient', $user->email)->sole()->message_id;
        $this->assertNotSame('', $messageId);

        // Somebody asked for that address to be forgotten: nothing says the account is theirs, so it stays
        $this->assertTrue($this->app->make(PersonalDataReaderInterface::class)->eraseFor(PersonalDataSubject::forEmail('ana@example.org'))->isRead());
        $this->app->make(EmailLogRepositoryInterface::class)->updateStatusByMessageId($messageId, EmailStatus::Bounced, ['ana@example.org']);

        $this->assertSame([0, 1], [($sweep = $this->sweepOn(self::LEAVES))->deactivated, $sweep->unreachable]);
        $this->assertNotSoftDeleted($user);
        // Not stuck: warned again, and this time its mail can be followed
        $this->assertSame(1, $this->sweepOn('2028-04-11 10:00:00')->warned);
        $this->assertSame(1, $this->sweepOn('2028-05-11 10:00:00')->deactivated);
    }

    public function test_once_some_days_pass_without_a_bounce_the_mail_log_is_not_needed(): void
    {
        $this->unused();
        $this->sweepOn(self::WARNED);
        $this->sweepOn('2028-02-11 10:00:00');
        $this->assertNull(AccountInactivityNoticeModel::query()->sole()->arrived_at);
        $this->sweepOn('2028-02-12 10:00:00');
        $this->assertNotNull(AccountInactivityNoticeModel::query()->sole()->arrived_at);
        EmailLogModel::query()->delete();

        $this->assertSame(1, $this->sweepOn(self::LEAVES)->deactivated);
    }

    /** The provider may still tell after those days */
    public function test_a_late_bounce_undoes_a_warning_taken_as_arrived(): void
    {
        $user = $this->unused();
        $this->sweepOn(self::WARNED);
        $this->sweepOn('2028-02-12 10:00:00');
        EmailLogModel::query()->where('recipient', $user->email)->update(['status' => EmailStatus::Bounced]);

        $this->assertSame([0, 1], [($sweep = $this->sweepOn(self::LEAVES))->deactivated, $sweep->unreachable]);
        $this->assertNotSoftDeleted($user);
    }

    public function test_a_run_cut_short_while_sending_warned_nobody_and_is_done_again(): void
    {
        $user = $this->unused();
        Carbon::setTestNow(self::WARNED);
        AccountInactivityNoticeModel::query()->create(['user_id' => $user->id, 'created_at' => self::WARNED, 'leaves_at' => self::LEAVES]);

        // Another run may still be sending it
        $this->assertEquals(new InactiveAccountsSweepDTO, $this->sweepOn('2028-02-09 10:30:00'));
        $this->assertDatabaseCount('account_inactivity_notices', 1);

        $this->assertSame(1, $this->sweepOn('2028-02-10 10:00:00')->warned);
        $this->assertCount(1, $this->mailsTo($user, AccountInactivityNotification::class));
        // The whole notice counts from the mail that left
        $this->assertSame(0, $this->sweepOn(self::LEAVES)->deactivated);
        $this->assertSame(1, $this->sweepOn('2028-03-11 10:00:00')->deactivated);
    }

    public function test_a_run_cut_short_deactivates_nobody_even_when_the_next_one_comes_past_the_day(): void
    {
        $user = $this->unused();
        AccountInactivityNoticeModel::query()->create(['user_id' => $user->id, 'created_at' => self::WARNED, 'leaves_at' => self::LEAVES]);
        Carbon::setTestNow('2028-03-20 10:00:00');

        try {
            $this->app->make(AccountDeletionInterface::class)->request((string) $user->id, AccountDeletionReason::Inactivity);
            $this->fail('Nothing says that it was warned.');
        } catch (AccountDeletionRefusedException $refused) {
            $this->assertSame(AccountDeletionRefusal::NotInactive, $refused->reason);
        }

        $this->assertSame([1, 0], [($sweep = $this->sweepOn('2028-03-20 10:00:00'))->warned, $sweep->deactivated]);
        $this->assertNotSoftDeleted($user);
    }

    /** Sent inside its transaction, by a version that did not keep which mail it was: a bounce may have been lost */
    public function test_a_warning_from_before_mails_were_followed_is_given_again(): void
    {
        $user = $this->unused();
        EmailLogModel::factory()->create(['recipient' => $user->email, 'status' => EmailStatus::Sent, 'created_at' => self::WARNED]);
        AccountInactivityNoticeModel::query()->create(['user_id' => $user->id, 'sent_at' => self::WARNED, 'leaves_at' => self::LEAVES]);

        $sweep = $this->sweepOn(self::LEAVES);

        // At once, and with the whole notice again; nobody is told that it did not arrive
        $this->assertSame([1, 0, 0], [$sweep->warned, $sweep->deactivated, $sweep->unreachable]);
        $this->assertNotSoftDeleted($user);
        $this->assertSame(0, $this->sweepOn('2028-04-08 10:00:00')->deactivated);
        $this->assertSame(1, $this->sweepOn('2028-04-09 10:00:00')->deactivated);
    }

    public function test_one_from_before_that_bounced_still_waits_before_the_next(): void
    {
        $user = $this->unused();
        AccountInactivityNoticeModel::query()->create(['user_id' => $user->id, 'sent_at' => self::WARNED, 'leaves_at' => self::LEAVES, 'undelivered_at' => '2028-02-10 10:00:00']);

        $this->assertEquals(new InactiveAccountsSweepDTO, $this->sweepOn(self::LEAVES));
        $this->assertSame(1, $this->sweepOn('2028-04-11 10:00:00')->warned);
    }

    public function test_two_runs_at_once_warn_once(): void
    {
        $user = $this->unused();
        $second = null;
        // The second one comes while the first one is sending
        Event::listen(NotificationSending::class, function () use (&$second): void {
            $second ??= $this->app->make(InactiveAccountsInterface::class)->sweep();
        });

        $this->assertSame(1, $this->sweepOn(self::WARNED)->warned);

        $this->assertEquals(new InactiveAccountsSweepDTO, $second);
        $this->assertCount(1, $this->mailsTo($user, AccountInactivityNotification::class));
        $this->assertSame(1, $this->sweepOn(self::LEAVES)->deactivated);
    }

    /** Deactivated and brought back while its mail leaves: what is written down afterwards must not bring the warning back */
    public function test_an_account_that_changes_while_it_is_warned_is_not_left_warned(): void
    {
        $user = $this->unused();
        Event::listen(NotificationSending::class, static function () use ($user): void {
            $user->refresh()->delete();
            $user->restore();
        });

        $this->sweepOn(self::WARNED);

        $this->assertDatabaseCount('account_inactivity_notices', 0);
        $this->assertNotSoftDeleted($user);
    }

    public function test_a_bounce_before_the_warning_or_a_complaint_do_not_undo_it(): void
    {
        $user = $this->unused();
        Carbon::setTestNow('2028-01-01 10:00:00');
        EmailLogModel::factory()->create(['recipient' => $user->email, 'status' => EmailStatus::Bounced]);
        $this->sweepOn(self::WARNED);
        EmailLogModel::factory()->create(['recipient' => $user->email, 'status' => EmailStatus::Complained]);

        $this->assertSame(1, $this->sweepOn(self::LEAVES)->deactivated);
    }

    public function test_using_the_account_after_the_warning_keeps_it(): void
    {
        $user = $this->unused();
        $this->sweepOn(self::WARNED);
        Carbon::setTestNow('2028-03-01 10:00:00');
        $this->app->make(AccountUse::class)->signedIn($user);

        $this->assertEquals(new InactiveAccountsSweepDTO, $this->sweepOn(self::LEAVES));
        $this->assertNotSoftDeleted($user);
        $this->assertDatabaseCount('account_inactivity_notices', 0);
        // Another whole period from that day
        $this->assertSame(0, $this->sweepOn('2030-01-29 10:00:00')->warned);
        $this->assertSame(1, $this->sweepOn('2030-01-31 10:00:00')->warned);
    }

    public function test_a_warning_of_an_account_deactivated_meanwhile_does_not_count(): void
    {
        $user = $this->unused();
        $this->sweepOn(self::WARNED);
        // The administration deactivates it and brings it back: meanwhile nobody could sign in to keep it
        $user->refresh()->delete();
        $user->restore();

        $sweep = $this->sweepOn(self::LEAVES);

        $this->assertSame([1, 0], [$sweep->warned, $sweep->deactivated]);
        $this->assertNotSoftDeleted($user);
    }

    /**
     * @param  Closure(self, UserModel): void  $change
     */
    #[DataProvider('accountsThatAreKept')]
    public function test_some_accounts_are_never_touched(Closure $change): void
    {
        $user = $this->unused();
        $change($this, $user);

        $this->assertEquals(new InactiveAccountsSweepDTO, $this->sweepOn(self::WARNED), 'warned');
        $this->assertSame([], $this->mailsTo($user, AccountInactivityNotification::class));
    }

    /**
     * @param  Closure(self, UserModel): void  $change
     */
    #[DataProvider('accountsThatAreKept')]
    public function test_nor_once_they_were_warned(Closure $change): void
    {
        $user = $this->unused();
        $this->sweepOn(self::WARNED);
        $change($this, $user);

        $this->assertSame(0, $this->sweepOn(self::LEAVES)->deactivated);
        $this->assertSame(0, AccountDeletionModel::query()->where('reason', AccountDeletionReason::Inactivity)->count());
        $this->assertDatabaseCount('account_inactivity_notices', 0);
    }

    /**
     * @return iterable<string, array{Closure(self, UserModel): void}>
     */
    public static function accountsThatAreKept(): iterable
    {
        yield 'a member of the association' => [static fn (self $test, UserModel $user) => $test->giveRole($user, 'socio')];
        yield 'in the members register, without the role' => [static function (self $test, UserModel $user): void {
            $test->fakeAssociationMemberHistoryProvider()->members[] = new FakeRegisterMember(MembershipDay::fromString('2026-01-01'), accountId: (string) $user->id);
        }];
        yield 'nothing known of its membership' => [static function (self $test): void {
            $test->app->instance(AssociationMemberHistoryInterface::class, new FakeAssociationMemberHistory(gap: MemberHistoryGap::RegisterWithoutHistory));
        }];
        yield 'one the batch says is a member, whatever its roles' => [static function (self $test, UserModel $user): void {
            $test->app->instance(AssociationMembersAmongInterface::class, new readonly class((string) $user->id) implements AssociationMembersAmongInterface
            {
                public function __construct(private string $member) {}

                public function among(array $userIds): array
                {
                    return in_array($this->member, $userIds, true) ? [$this->member => true] : [];
                }
            });
        }];
        yield 'a site whose members register is not there now' => [static function (self $test): void {
            SettingModel::query()->create(['key' => MembersRegisterMemory::SEEN_AT, 'value' => '2026-01-01T09:00:00Z']);
        }];
        yield 'any other role' => [static fn (self $test, UserModel $user) => $test->giveRole($user, 'treasury')];
        yield 'a role paused for want of two-factor authentication' => [static function (self $test, UserModel $user): void {
            $test->giveRole($user, 'treasury');
            RoleModel::query()->where('name', 'treasury')->update(['requires_two_factor' => true]);
        }];
        yield 'deactivated by the administration' => [static function (self $test, UserModel $user): void {
            $user->refresh()->delete();
        }];
        yield 'on its way out' => [static function (self $test, UserModel $user): void {
            $test->app->make(AccountDeletionInterface::class)->request((string) $user->id, AccountDeletionReason::OwnRequest);
        }];
        yield 'a bot' => [static function (self $test, UserModel $user): void {
            DB::table('users')->where('id', $user->id)->update(['bot_key' => 'forum.helper']);
        }];
        yield 'anonymized' => [static function (self $test, UserModel $user): void {
            DB::table('users')->where('id', $user->id)->update(['anonymized_at' => now()]);
        }];
        yield 'nobody can be told not to be a member' => [static function (self $test): void {
            $test->app->make(SettingsServiceInterface::class)->set('association_member_role', 'member');
        }];
    }

    public function test_a_register_that_cannot_tell_who_is_a_member_is_told_once_a_run(): void
    {
        $log = Log::spy();
        $this->unused();
        $this->unused();
        $message = 'Accounts past their period of inactivity were left alone: whether they are members of the association is not known.';
        $this->app->instance(AssociationMemberHistoryInterface::class, new FakeAssociationMemberHistory(gap: MemberHistoryGap::RegisterWithoutHistory));

        // To be warned, but their period is not over: nothing is late yet
        $this->assertEquals(new InactiveAccountsSweepDTO, $this->sweepOn(self::WARNED));
        $log->shouldNotHaveReceived('warning', static fn (string $line): bool => $line === $message);

        $this->assertEquals(new InactiveAccountsSweepDTO(membershipUnknown: 2), $this->sweepOn(self::LEAVES));
        $log->shouldHaveReceived('warning')->withArgs(static fn (string $line, array $context = []): bool => $line === $message && $context === ['accounts' => 2])->once();
        $this->assertSame([], $this->notices());
    }

    public function test_a_failure_before_the_day_is_no_failed_deactivation(): void
    {
        $user = $this->unused();
        $this->sweepOn(self::WARNED);
        $down = new FakeAssociationMemberHistory(failure: new RuntimeException('down'));
        $this->app->instance(AssociationMemberHistoryInterface::class, $down);

        $this->assertEquals(new InactiveAccountsSweepDTO, $this->sweepOn('2028-03-01 10:00:00'));
        $this->assertSame([], $this->notices());
        $this->assertDatabaseCount('account_inactivity_notices', 1);

        // On its day it is one
        $this->assertSame(1, $this->sweepOn(self::LEAVES)->failed);
        $this->assertCount(1, $this->notices());
        $this->assertNotSoftDeleted($user);

        // A longer period since: its day passed, but it is not to leave
        $this->policy(FakeRetentionPolicy::defaults()->with(RetentionPeriodKey::AccountInactivity, 3));
        $this->assertEquals(new InactiveAccountsSweepDTO, $this->sweepOn('2028-03-11 10:00:00'));
    }

    public function test_whoever_the_register_says_left_is_not_kept(): void
    {
        $user = $this->unused();
        $this->fakeAssociationMemberHistoryProvider()->members[] = new FakeRegisterMember(MembershipDay::fromString('2026-01-01'), MembershipDay::fromString('2026-12-31'), (string) $user->id);

        $this->assertSame(1, $this->sweepOn(self::WARNED)->warned);
        $this->assertSame(1, $this->sweepOn(self::LEAVES)->deactivated);
    }

    /** The module that keeps the register stops (core#1260): a member without the role is not taken for somebody else */
    public function test_when_the_members_register_goes_nobody_is_touched_until_it_is_back(): void
    {
        $member = $this->unused();
        $other = $this->unused();
        $register = new FakeRegisterMember(MembershipDay::fromString('2026-01-01'), accountId: (string) $member->id);
        $this->fakeAssociationMemberHistoryProvider()->members[] = $register;
        $this->assertSame(1, $this->sweepOn(self::WARNED)->warned);

        $this->withoutAssociationMemberHistoryProvider();
        $sweep = $this->sweepOn(self::LEAVES);

        $this->assertSame([0, 0, 0, 2], [$sweep->deactivated, $sweep->failed, $sweep->warned, $sweep->membershipUnknown]);
        $this->assertDatabaseCount('account_inactivity_notices', 0);
        $this->assertSame([], $this->mailsTo($member, AccountInactivityNotification::class));

        // Back, whoever is no member is warned again from the start
        $this->fakeAssociationMemberHistoryProvider()->members[] = $register;
        $sweep = $this->sweepOn('2028-03-20 10:00:00');
        $this->assertSame([0, 1], [$sweep->deactivated, $sweep->warned]);
        $this->assertCount(2, $this->mailsTo($other, AccountInactivityNotification::class));
        $this->assertSame([], $this->mailsTo($member, AccountInactivityNotification::class));
    }

    public function test_the_register_is_remembered_while_the_period_is_switched_off(): void
    {
        $this->unused();
        $this->fakeAssociationMemberHistoryProvider();
        $this->policy(FakeRetentionPolicy::defaults()->disabled(RetentionPeriodKey::AccountInactivity));
        $this->sweepOn('2027-01-01 10:00:00');

        $this->withoutAssociationMemberHistoryProvider();
        $this->policy(FakeRetentionPolicy::defaults());

        $this->assertSame([0, 1], [($sweep = $this->sweepOn(self::LEAVES))->warned, $sweep->membershipUnknown]);
    }

    public function test_once_the_administration_says_there_is_no_register_everybody_is_warned_first(): void
    {
        $user = $this->unused();
        $this->fakeAssociationMemberHistoryProvider();
        $this->sweepOn('2027-01-01 10:00:00');
        $this->withoutAssociationMemberHistoryProvider();
        $this->sweepOn(self::LEAVES);

        $this->assertTrue($this->app->make(MembersRegisterMemoryInterface::class)->retire((string) $this->admin->id));

        $sweep = $this->sweepOn('2028-03-11 10:00:00');
        $this->assertSame([0, 1], [$sweep->deactivated, $sweep->warned]);
        $this->assertNotSoftDeleted($user);
        $this->assertSame(0, $this->sweepOn('2028-04-09 10:00:00')->deactivated);
        $this->assertSame(1, $this->sweepOn('2028-04-10 10:00:00')->deactivated);
    }

    /** Whoever joined the association since the warning, with no register to say so, is told before anything happens */
    public function test_a_warning_from_before_does_not_count_once_there_is_no_register(): void
    {
        $user = $this->unused();
        $this->fakeAssociationMemberHistoryProvider();
        $this->assertSame(1, $this->sweepOn(self::WARNED)->warned);
        $this->withoutAssociationMemberHistoryProvider();

        // Said before any run finds the register missing, which would forget the warning
        Carbon::setTestNow('2028-03-09 12:00:00');
        $this->assertTrue($this->app->make(MembersRegisterMemoryInterface::class)->retire((string) $this->admin->id));

        $sweep = $this->sweepOn(self::LEAVES);
        $this->assertSame([0, 1], [$sweep->deactivated, $sweep->warned]);
        $this->assertNotSoftDeleted($user);
        $this->assertSame(0, $this->sweepOn('2028-04-08 10:00:00')->deactivated);
        $this->assertSame(1, $this->sweepOn('2028-04-09 10:00:00')->deactivated);
    }

    public function test_saying_it_again_later_keeps_the_warnings_given_since(): void
    {
        $this->unused();
        $this->sweepOn(self::WARNED);

        $this->app->make(MembersRegisterMemoryInterface::class)->retire((string) $this->admin->id);

        $this->assertDatabaseCount('account_inactivity_notices', 1);
    }

    public function test_no_caller_deactivates_anybody_while_the_register_is_missing(): void
    {
        $user = $this->unused();
        $this->fakeAssociationMemberHistoryProvider();
        $this->sweepOn(self::WARNED);
        $this->withoutAssociationMemberHistoryProvider();
        Carbon::setTestNow(self::LEAVES);

        try {
            $this->app->make(AccountDeletionInterface::class)->request((string) $user->id, AccountDeletionReason::Inactivity);
            $this->fail('It was deactivated around the rule.');
        } catch (AccountDeletionRefusedException $refused) {
            $this->assertSame(AccountDeletionRefusal::NotInactive, $refused->reason);
        }

        $this->assertNotSoftDeleted($user);
    }

    public function test_when_nobody_can_say_whether_there_was_a_register_nobody_is_touched(): void
    {
        $user = $this->unused();
        $this->sweepOn(self::WARNED);
        $this->app->instance(MembersRegisterMemoryInterface::class, new class implements MembersRegisterMemoryInterface
        {
            public function remember(): void {}

            public function isMissing(): bool
            {
                throw new RuntimeException('down');
            }

            public function retire(string $actorId): bool
            {
                return false;
            }
        });

        $this->assertSame([0, 1], [($sweep = $this->sweepOn(self::LEAVES))->deactivated, $sweep->failed]);
        $this->assertNotSoftDeleted($user);
        $this->assertDatabaseCount('account_inactivity_notices', 1);
    }

    public function test_when_the_register_cannot_be_read_nobody_is_touched(): void
    {
        $user = $this->unused();
        $this->sweepOn(self::WARNED);
        $this->app->instance(AssociationMemberHistoryInterface::class, new FakeAssociationMemberHistory(failure: new RuntimeException('down')));

        $this->assertSame([0, 1], [($sweep = $this->sweepOn(self::LEAVES))->deactivated, $sweep->failed]);
        $this->assertNotSoftDeleted($user);
    }

    public function test_when_the_members_cannot_be_read_nobody_is_touched(): void
    {
        $user = $this->unused();
        $this->sweepOn(self::WARNED);
        $this->app->bind(AssociationMembersAmongInterface::class, static fn (): AssociationMembersAmongInterface => new class implements AssociationMembersAmongInterface
        {
            public function among(array $userIds): array
            {
                throw new RuntimeException('down');
            }
        });

        $sweep = $this->sweepOn(self::LEAVES);

        $this->assertSame([0, 1], [$sweep->deactivated, $sweep->failed]);
        $this->assertNotSoftDeleted($user);
        $this->assertDatabaseCount('account_inactivity_notices', 1);
    }

    public function test_accounts_from_before_count_from_the_day_use_began_to_be_written_down(): void
    {
        $old = $this->unused(lastUse: null, createdAt: '2019-05-01 10:00:00');
        SettingModel::query()->where('key', AccountUse::COUNTED_SINCE)->delete();

        // The first run after deploying: nobody is inactive all at once
        $this->assertEquals(new InactiveAccountsSweepDTO, $this->sweepOn('2027-01-15 10:00:00'));
        $this->assertStoredDay('2027-01-15 10:00:00');
        $this->assertNull($old->refresh()->last_active_at);

        $this->assertSame(0, $this->sweepOn('2028-12-15 10:00:00')->warned);
        $this->assertSame(1, $this->sweepOn('2028-12-16 10:00:00')->warned);
        $this->assertSame('2029-01-15', AccountInactivityNoticeModel::query()->sole()->leaves_at->format('Y-m-d'));
    }

    public function test_an_account_never_used_counts_from_its_creation(): void
    {
        $this->unused(lastUse: null, createdAt: '2026-06-01 10:00:00');

        $this->assertSame(0, $this->sweepOn('2028-05-01 10:00:00')->warned);
        $this->assertSame(1, $this->sweepOn('2028-05-02 10:00:00')->warned);
    }

    /** Nor accounts whose last use is known: warned and past their day, they stay all the same */
    #[DataProvider('daysThatCannotBeTrusted')]
    public function test_without_a_day_to_count_from_nobody_is_touched(?string $stored): void
    {
        $user = $this->unused();
        $this->sweepOn(self::WARNED);
        $this->unused(lastUse: null, createdAt: '2019-05-01 10:00:00');
        SettingModel::query()->where('key', AccountUse::COUNTED_SINCE)->update(['value' => $stored]);

        $this->assertEquals(new InactiveAccountsSweepDTO, $this->sweepOn(self::LEAVES));
        $this->assertNotSoftDeleted($user);
        // Never written again: a mistake is put right by hand
        $this->assertSame($stored, SettingModel::query()->where('key', AccountUse::COUNTED_SINCE)->value('value'));

        $this->expectExceptionMessage('The day the use of accounts began to be written down cannot be read.');
        $this->app->make(AccountDeletionInterface::class)->request((string) $user->id, AccountDeletionReason::Inactivity);
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function daysThatCannotBeTrusted(): iterable
    {
        yield 'empty' => [null];
        yield 'blank' => [''];
        yield 'words' => ['yesterday'];
        yield 'without a zone' => ['2026-01-01 10:00:00'];
        yield 'no such day' => ['2026-02-31T10:00:00Z'];
        yield 'still to come' => ['2050-01-01T10:00:00Z'];
    }

    public function test_when_the_day_to_count_from_cannot_be_read_nobody_is_touched(): void
    {
        $user = $this->unused();
        $this->sweepOn(self::WARNED);
        $settings = Mockery::mock(SettingsServiceInterface::class);
        $settings->allows('isLoginEnabled')->andReturn(true);
        $this->policy(FakeRetentionPolicy::defaults());
        $settings->allows('getStored')->with(AccountUse::COUNTED_SINCE)->andThrow(new RuntimeException('down'));
        $this->app->instance(SettingsServiceInterface::class, $settings);

        $this->assertEquals(new InactiveAccountsSweepDTO, $this->sweepOn(self::LEAVES));
        $this->assertNotSoftDeleted($user);
    }

    public function test_the_day_to_count_from_is_written_once_and_when_lost_never_with_an_earlier_one(): void
    {
        $user = $this->unused();
        $this->sweepOn(self::WARNED);
        $this->assertStoredDay('2026-01-01 10:00:00');

        // Lost: that run touches nobody, and the accounts never used start again from it
        SettingModel::query()->where('key', AccountUse::COUNTED_SINCE)->delete();
        $this->assertEquals(new InactiveAccountsSweepDTO, $this->sweepOn(self::LEAVES));
        $this->assertNotSoftDeleted($user);
        $this->assertStoredDay(self::LEAVES);
    }

    public function test_when_the_limit_of_a_run_delays_the_warning_it_delays_the_deactivation(): void
    {
        $this->unusedInBulk(AccountDeletionRules::INACTIVITY_MAILS_PER_RUN + 1);
        // The day the period ends, already: the ones left out are warned later than it
        $this->assertSame(AccountDeletionRules::INACTIVITY_MAILS_PER_RUN, $this->sweepOn(self::LEAVES)->warned);
        $leftOut = UserModel::query()->where('last_active_at', '=', self::LAST_USE)
            ->whereNotIn('id', AccountInactivityNoticeModel::query()->select('user_id'))->sole();
        $this->assertSame([1, 0], [($sweep = $this->sweepOn('2028-03-15 10:00:00'))->warned, $sweep->deactivated]);
        AccountInactivityNoticeModel::query()->whereKeyNot($leftOut->id)->delete();
        DB::table('users')->where('id', '!=', $leftOut->id)->update(['last_active_at' => '2028-03-15 10:00:00']);

        // 30 days after its own warning, not after the others'
        $this->assertSame(0, $this->sweepOn('2028-04-09 10:00:00')->deactivated);
        $this->assertSame(0, $this->sweepOn('2028-04-14 09:59:59')->deactivated);
        $this->assertSame(1, $this->sweepOn('2028-04-14 10:00:00')->deactivated);
        $this->assertSoftDeleted($leftOut);
    }

    public function test_cancelling_the_deletion_counts_as_using_the_account(): void
    {
        $user = $this->unused();
        $this->sweepOn(self::WARNED);
        $this->sweepOn(self::LEAVES);
        Carbon::setTestNow('2028-03-15 10:00:00');

        $this->assertTrue($this->app->make(AccountDeletionInterface::class)->cancel(AccountDeletionModel::query()->sole()->id));

        $this->assertTrue($user->refresh()->last_active_at?->equalTo('2028-03-15 10:00:00'));
        $this->assertEquals(new InactiveAccountsSweepDTO, $this->sweepOn('2028-03-16 10:00:00'));
        $this->assertNotSoftDeleted($user);
    }

    public function test_nobody_is_deactivated_for_lack_of_use_around_the_rule(): void
    {
        $user = $this->unused();
        Carbon::setTestNow('2029-01-01 10:00:00');

        // Unused for long, but not warned
        $this->expectExceptionObject(AccountDeletionRefusedException::because(AccountDeletionRefusal::NotInactive));

        $this->app->make(AccountDeletionInterface::class)->request((string) $user->id, AccountDeletionReason::Inactivity);
    }

    public function test_the_administration_gets_one_notice_for_the_whole_run(): void
    {
        app()->setLocale('es');
        $this->unused();
        $this->unused();
        $this->sweepOn(self::WARNED);
        $this->assertSame([], $this->notices());
        $this->withInactiveModules(['surveys']);

        $this->assertSame(2, $this->sweepOn(self::LEAVES)->deactivated);

        $notices = $this->notices();
        $this->assertCount(1, $notices);
        $this->assertSame([2, 0, 0], [$notices[0]->deactivated, $notices[0]->failed, $notices[0]->unreachable]);
        $this->assertCount(1, $notices[0]->inactiveModules);
        $lines = array_map(strval(...), $notices[0]->toMail($this->admin)->introLines);
        // Each thing with what to do about it next to it; the bell only says what happened
        $this->assertCount(4, $lines);
        $this->assertSame('Se han desactivado 2 cuentas que nadie usaba. Sus datos se borrarán el 24/03/2028.', $lines[0]);
        $this->assertStringStartsWith('Cada persona recibe un correo', $lines[1]);
        $this->assertStringContainsString('surveys', $lines[2]);
        $this->assertSame($lines[0].' '.$lines[2], $notices[0]->toSiteNotification($this->admin)->body);
        $this->assertSame([], $this->mailsTo($this->admin, ModulesToBeLeftOutNotification::class));
    }

    public function test_one_that_fails_stops_nobody_and_is_told_once_for_all(): void
    {
        $log = Log::spy();
        $broken = $this->unused();
        $fine = $this->unused();
        $this->sweepOn(self::WARNED);
        $this->offerPersonalData(
            $this->app->make(AccountPersonalDataSource::class),
            new FakePersonalDataSource('forum.posts', erase: static function (PersonalDataSubject $subject) use ($broken): PersonalDataErasureDTO {
                if ($subject->userId() === (string) $broken->id) {
                    throw new RuntimeException('Ana Prueba is broken');
                }

                return PersonalDataErasureDTO::erased();
            }),
        );

        $sweep = $this->sweepOn(self::LEAVES);

        $this->assertSame([1, 1, ['forum.posts']], [$sweep->deactivated, $sweep->failed, $sweep->failedSources]);
        $this->assertSoftDeleted($fine);
        $this->assertNotSoftDeleted($broken);
        $this->assertCount(1, $this->notices());
        $this->assertSame(['forum.posts'], $this->notices()[0]->sources);
        // Nobody asked for it: the notice of somebody who could not leave is not for this
        $this->assertSame([], $this->mailsTo($this->admin, DeletionsBlockedNotification::class));
        $log->shouldHaveReceived('error')->withArgs(static fn (string $message, array $context = []): bool => $message === 'An inactive account could not be deactivated; it is tried again on the next run'
            && $context === ['user_id' => (string) $broken->id, 'reason' => 'personal_data_unavailable', 'sources' => ['forum.posts']])->once();
    }

    public function test_one_that_cannot_be_warned_does_not_stop_the_others_and_nothing_personal_is_logged(): void
    {
        $log = Log::spy();
        $broken = $this->unused(['email' => 'ana@example.org']);
        $this->unused();
        $this->refuseMailTo('ana@example.org');

        $sweep = $this->sweepOn(self::WARNED);

        $this->assertSame([1, 1], [$sweep->warned, $sweep->notWarned]);
        $log->shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context = []): bool => $message === 'An inactive account could not be warned; it is tried again on the next run.'
            && $context === ['user_id' => (string) $broken->id, 'exception' => TransportException::class])->once();
        $log->shouldNotHaveReceived('warning', static fn (string $message, array $context = []): bool => str_contains($message.json_encode($context), 'ana@example.org'));
    }

    public function test_a_failed_try_does_not_count_against_the_warning_that_follows(): void
    {
        $user = $this->unused();
        $this->refuseMailTo(null);
        $this->sweepOn(self::WARNED);
        $this->assertSame(1, EmailLogModel::query()->where('recipient', $user->email)->where('status', EmailStatus::Failed)->count());
        $this->refuseMailTo('nobody@example.org');

        $this->assertSame(1, $this->sweepOn('2028-02-10 10:00:00')->warned);
        $this->assertSame(1, $this->sweepOn('2028-03-11 10:00:00')->deactivated);
    }

    public function test_the_mail_to_come_back_is_sent_before_going_on_and_when_it_fails_the_administration_knows(): void
    {
        app()->setLocale('es');
        $user = $this->unused();
        $this->sweepOn(self::WARNED);
        $this->refuseMailTo($user->email);
        Queue::fake();

        $sweep = $this->sweepOn(self::LEAVES);

        $this->assertSame([1, 1], [$sweep->deactivated, $sweep->unmailed]);
        $this->assertSoftDeleted($user);
        // Left in the queue to be tried again
        Queue::assertPushed(SendQueuedNotifications::class, static fn (SendQueuedNotifications $job): bool => $job->notification instanceof AccountDeletionRequestedNotification);
        Queue::assertPushed(SendQueuedNotifications::class, static fn (SendQueuedNotifications $job): bool => $job->notification instanceof InactiveAccountsNotification
            && $job->notification->unmailed === 1);
    }

    public function test_a_mail_to_come_back_stopped_without_an_error_is_told_too(): void
    {
        $user = $this->unused();
        $this->sweepOn(self::WARNED);
        Event::listen(NotificationSending::class, static fn (NotificationSending $event): ?bool => $event->notification instanceof AccountDeletionRequestedNotification ? false : null);
        Queue::fake();

        $sweep = $this->sweepOn(self::LEAVES);

        $this->assertSame([1, 1], [$sweep->deactivated, $sweep->unmailed]);
        $this->assertSoftDeleted($user);
        Queue::assertPushed(SendQueuedNotifications::class, static fn (SendQueuedNotifications $job): bool => $job->notification instanceof AccountDeletionRequestedNotification
            // As the queue keeps it
            && unserialize(serialize($job->notification)) instanceof AccountDeletionRequestedNotification);
    }

    public function test_the_sending_limit_leaves_nobody_deactivated_without_the_link(): void
    {
        $this->unused();
        $this->unused();
        $this->unused();
        $this->sweepOn(self::WARNED);
        // Room for two more, on a worker that has not run: each mail counts before the next account
        $quota = Mockery::mock(EmailQuotaServiceInterface::class);
        $quota->allows('canSendEmail')->andReturnUsing(static fn (): bool => EmailLogModel::query()->where('created_at', '>=', self::LEAVES)->count() < 2);
        $this->app->instance(EmailQuotaServiceInterface::class, $quota);
        Queue::fake();

        $sweep = $this->sweepOn(self::LEAVES);

        $this->assertSame([2, 0], [$sweep->deactivated, $sweep->unmailed]);
        $this->assertSame(1, AccountInactivityNoticeModel::query()->count());
    }

    public function test_tries_that_fail_count_towards_the_limit_of_a_run(): void
    {
        $this->unusedInBulk(AccountDeletionRules::INACTIVITY_MAILS_PER_RUN + 5);
        $this->refuseMailTo(null);

        $this->assertSame(AccountDeletionRules::INACTIVITY_MAILS_PER_RUN, $this->sweepOn(self::WARNED)->notWarned);
    }

    public function test_deactivations_and_warnings_share_the_limit_of_a_run(): void
    {
        $this->unused();
        $this->sweepOn(self::WARNED);
        $this->unusedInBulk(AccountDeletionRules::INACTIVITY_MAILS_PER_RUN);

        $sweep = $this->sweepOn(self::LEAVES);

        $this->assertSame([1, AccountDeletionRules::INACTIVITY_MAILS_PER_RUN - 1], [$sweep->deactivated, $sweep->warned]);
    }

    public function test_many_accounts_are_warned_little_by_little(): void
    {
        $this->unusedInBulk(AccountDeletionRules::INACTIVITY_MAILS_PER_RUN + 2);

        $this->assertSame(AccountDeletionRules::INACTIVITY_MAILS_PER_RUN, $this->sweepOn(self::WARNED)->warned);
        $this->assertSame(2, $this->sweepOn('2028-02-10 10:00:00')->warned);
        // Both warned a day late: the whole notice all the same
        $this->assertSame(2, AccountInactivityNoticeModel::query()->where('leaves_at', '>=', '2028-03-11 00:00:00')->count());
    }

    public function test_the_command_says_how_many(): void
    {
        $this->unused();
        Carbon::setTestNow(self::WARNED);

        $this->artisanCommand('accounts:sweep-inactive')
            ->expectsOutput('Warned: 1, not warned: 0, deactivated: 0, failed: 0, unreachable: 0, membership unknown: 0')
            ->assertSuccessful();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function unused(array $attributes = [], ?string $lastUse = self::LAST_USE, string $createdAt = '2026-01-01 10:00:00'): UserModel
    {
        $user = UserModel::factory()->create($attributes);
        DB::table('users')->where('id', $user->id)->update(['last_active_at' => $lastUse, 'created_at' => $createdAt]);

        return $user->refresh();
    }

    private function giveRole(UserModel $user, string $name): void
    {
        $role = RoleModel::query()->firstOrCreate(['name' => $name], ['display_name' => $name]);
        $user->roles()->syncWithoutDetaching([$role->id]);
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

    private function sweepOn(string $now): InactiveAccountsSweepDTO
    {
        Carbon::setTestNow($now);

        return $this->app->make(InactiveAccountsInterface::class)->sweep();
    }

    /** Always kept in UTC, whatever the storage zone these tests write their moments in */
    private function assertStoredDay(string $moment): void
    {
        $this->assertSame(
            Carbon::parse($moment)->utc()->format('Y-m-d\TH:i:s\Z'),
            SettingModel::query()->where('key', AccountUse::COUNTED_SINCE)->value('value'),
        );
    }

    private function unusedInBulk(int $count): void
    {
        $users = [];
        for ($i = 0; $i < $count; $i++) {
            $users[] = [
                'id' => (string) Str::uuid7(), 'name' => 'x', 'email' => "unused{$i}@example.org", 'password' => 'x',
                'last_active_at' => self::LAST_USE, 'created_at' => self::LAST_USE, 'updated_at' => self::LAST_USE,
            ];
        }

        DB::table('users')->insert($users);
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return list<T>
     */
    private function mailsTo(UserModel $user, string $class): array
    {
        $mails = [];
        foreach ($this->sent as [, $notification, $notifiable]) {
            if ($notification instanceof $class && $notifiable instanceof UserModel && $notifiable->is($user)) {
                $mails[] = $notification;
            }
        }

        return $mails;
    }

    /**
     * @return list<InactiveAccountsNotification>
     */
    private function notices(): array
    {
        return $this->mailsTo($this->admin, InactiveAccountsNotification::class);
    }
}
