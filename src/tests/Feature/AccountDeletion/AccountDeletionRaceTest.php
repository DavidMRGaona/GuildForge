<?php

declare(strict_types=1);

namespace Tests\Feature\AccountDeletion;

use App\Application\AccountDeletion\DTOs\InactiveAccountsSweepDTO;
use App\Application\AccountDeletion\Services\AccountDeletionInterface;
use App\Application\AccountDeletion\Services\AccountRestorationInterface;
use App\Application\AccountDeletion\Services\DeactivatedAccountsInterface;
use App\Application\AccountDeletion\Services\DueAccountDeletionsInterface;
use App\Application\AccountDeletion\Services\InactiveAccountsInterface;
use App\Domain\AccountDeletion\Enums\AccountDeletionReason;
use App\Domain\AccountDeletion\Enums\AccountDeletionRefusal;
use App\Domain\AccountDeletion\Enums\AccountRestorationOutcome;
use App\Domain\AccountDeletion\Exceptions\AccountDeletionRefusedException;
use App\Domain\Mail\Enums\EmailStatus;
use App\Domain\Mail\Repositories\EmailLogRepositoryInterface;
use App\Infrastructure\AccountDeletion\AccountUse;
use App\Infrastructure\Persistence\Eloquent\Models\AccountInactivityNoticeModel;
use App\Infrastructure\Persistence\Eloquent\Models\DeactivatedAccountModel;
use App\Infrastructure\Persistence\Eloquent\Models\DeactivatedAccountNoticeModel;
use App\Infrastructure\Persistence\Eloquent\Models\EmailLogModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\SettingModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Notifications\AccountDeletion\AccountInactivityNotification;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Two requests at once (core#1057), on two connections: the first keeps its locks in an open
 * transaction while the second one tries, and must wait for it. Deletes every row it commits.
 */
final class AccountDeletionRaceTest extends TestCase
{
    use RefreshDatabase;

    private const string SECOND = 'account_deletion_race';

    /** @var list<string> */
    protected array $connectionsToTransact = [];

    /** @var list<UserModel> */
    private array $users = [];

    /** @var list<DeactivatedAccountNoticeModel> */
    private array $notices = [];

    private bool $adminRoleExisted = true;

    /** @var list<string>|null null when the test sent no mail */
    private ?array $mailsBefore = null;

    private ?string $countedSinceBefore = null;

    /** @var list<string> */
    private array $handlesBefore = [];

    protected function setUp(): void
    {
        // Before the application boots: with no wrapping transaction, booting it on SQLite would
        // leave the in-memory database marked as migrated for the next test classes
        $connection = getenv('DB_CONNECTION') ?: ($_ENV['DB_CONNECTION'] ?? '');
        if ($connection !== 'pgsql') {
            $this->markTestSkipped('Row locks need PostgreSQL');
        }

        parent::setUp();

        Notification::fake();
        $this->handlesBefore = array_values(DB::table('user_profile_handles')->pluck('handle_hash')->map(static fn (mixed $hash): string => (string) $hash)->all());
        $this->adminRoleExisted = RoleModel::query()->where('name', 'admin')->exists();
        config(['database.connections.'.self::SECOND => config('database.connections.'.config('database.default'))]);
    }

    protected function tearDown(): void
    {
        if ($this->app === null) {
            parent::tearDown();

            return;
        }

        DB::setDefaultConnection((string) config('database.default'));
        foreach ($this->users as $user) {
            UserModel::query()->withTrashed()->find($user->id)?->forceDelete();
        }
        foreach ($this->notices as $notice) {
            $notice->delete();
        }
        DB::table('user_profile_handles')->whereNotIn('handle_hash', $this->handlesBefore)->delete();
        if (! $this->adminRoleExisted) {
            RoleModel::query()->where('name', 'admin')->delete();
        }
        if ($this->mailsBefore !== null) {
            EmailLogModel::query()->whereNotIn('id', $this->mailsBefore)->delete();
            SettingModel::query()->where('key', AccountUse::COUNTED_SINCE)->delete();
            if ($this->countedSinceBefore !== null) {
                SettingModel::query()->create(['key' => AccountUse::COUNTED_SINCE, 'value' => $this->countedSinceBefore]);
            }
        }
        DB::purge(self::SECOND);
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_the_last_two_administrators_cannot_leave_at_once(): void
    {
        [$first, $second] = $this->users = [UserModel::factory()->admin()->create(), UserModel::factory()->admin()->create()];

        $this->whileOpen(
            fn () => $this->service()->request((string) $first->id, AccountDeletionReason::OwnRequest),
            function () use ($second): void {
                try {
                    $this->service()->request((string) $second->id, AccountDeletionReason::OwnRequest);
                    $this->fail('The second administrator did not wait for the first.');
                } catch (QueryException $exception) {
                    $this->assertSame('55P03', $exception->getCode(), 'Expected a lock timeout');
                }
            },
        );

        $this->assertSoftDeleted($first);

        try {
            $this->service()->request((string) $second->id, AccountDeletionReason::OwnRequest);
            $this->fail('Nobody would be left.');
        } catch (AccountDeletionRefusedException $refused) {
            $this->assertSame(AccountDeletionRefusal::LastAdministrator, $refused->reason);
        }
        $this->assertNotSoftDeleted($second);
    }

    public function test_an_account_cancelled_meanwhile_is_not_anonymized(): void
    {
        $user = UserModel::factory()->create();
        $this->users = [$user];
        $deletion = $this->service()->request((string) $user->id, AccountDeletionReason::OwnRequest)->deletion;

        $this->whileOpen(
            fn () => $this->assertTrue($this->service()->cancel($deletion->id)),
            function (): void {
                // Its day comes while the cancellation is still being saved
                Carbon::setTestNow(Carbon::now()->addDays(15));
                $sweep = $this->app->make(DueAccountDeletionsInterface::class)->complete();
                $this->assertSame([0, 1], [$sweep->completed, $sweep->failed], 'It waits, gives up and leaves it for the next run.');
            },
        );

        $sweep = $this->app->make(DueAccountDeletionsInterface::class)->complete();

        $this->assertSame([0, 0], [$sweep->completed, $sweep->failed]);
        $this->assertNotSoftDeleted($user);
        $this->assertNull($user->refresh()->anonymized_at);
    }

    public function test_a_deactivated_account_kept_meanwhile_is_not_anonymized(): void
    {
        $user = $this->deactivatedLongAgo(told: true);

        $this->whileOpen(
            fn () => $this->assertTrue($this->app->make(DeactivatedAccountsInterface::class)->keep((string) $user->id)),
            function (): void {
                $sweep = $this->app->make(DeactivatedAccountsInterface::class)->sweep();
                $this->assertSame([0, 1], [$sweep->anonymized, $sweep->failed], 'It waits, gives up and leaves it for the next run.');
            },
        );

        $sweep = $this->app->make(DeactivatedAccountsInterface::class)->sweep();

        $this->assertSame([0, 0, 0, 0], [$sweep->anonymized, $sweep->failed, $sweep->told, $sweep->notTold]);
        $this->assertNull($user->refresh()->anonymized_at);
        $this->assertNotNull(DeactivatedAccountModel::query()->findOrFail($user->id)->kept_at);
    }

    public function test_an_account_being_anonymized_is_not_restored(): void
    {
        $leaving = UserModel::factory()->create();
        $this->users = [$leaving];
        $this->service()->request((string) $leaving->id, AccountDeletionReason::OwnRequest);
        Carbon::setTestNow(Carbon::now()->addDays(15));

        $this->whileOpen(
            fn () => $this->assertSame(1, $this->app->make(DueAccountDeletionsInterface::class)->complete()->completed),
            fn () => $this->assertRestoringWaits($leaving),
        );

        $this->assertSame(AccountRestorationOutcome::Anonymized, $this->restoration()->restore((string) $leaving->id)->outcome);
        $this->assertSoftDeleted($leaving);
    }

    public function test_a_deactivated_account_being_anonymized_is_not_restored(): void
    {
        $user = $this->deactivatedLongAgo(told: true);

        $this->whileOpen(
            fn () => $this->assertSame(1, $this->app->make(DeactivatedAccountsInterface::class)->sweep()->anonymized),
            fn () => $this->assertRestoringWaits($user),
        );

        $this->assertSame(AccountRestorationOutcome::Anonymized, $this->restoration()->restore((string) $user->id)->outcome);
        $this->assertSoftDeleted($user);
    }

    public function test_an_account_restored_meanwhile_is_not_anonymized(): void
    {
        $leaving = UserModel::factory()->create();
        $this->users[] = $leaving;
        $this->service()->request((string) $leaving->id, AccountDeletionReason::OwnRequest);
        $user = $this->deactivatedLongAgo(told: true);
        Carbon::setTestNow(Carbon::now()->addDays(15));
        $due = fn (): DueAccountDeletionsInterface => $this->app->make(DueAccountDeletionsInterface::class);
        $deactivated = fn (): DeactivatedAccountsInterface => $this->app->make(DeactivatedAccountsInterface::class);

        $this->whileOpen(
            function () use ($leaving, $user): void {
                $this->assertTrue($this->restoration()->restore((string) $leaving->id)->isRestored());
                $this->assertTrue($this->restoration()->restore((string) $user->id)->isRestored());
            },
            function () use ($due, $deactivated): void {
                // Both runs wait, give up and leave it for the next one
                $sweep = $due()->complete();
                $this->assertSame([0, 1], [$sweep->completed, $sweep->failed]);
                $sweep = $deactivated()->sweep();
                $this->assertSame([0, 1], [$sweep->anonymized, $sweep->failed]);
            },
        );

        $this->assertSame([0, 0], [$due()->complete()->completed, $deactivated()->sweep()->anonymized]);
        foreach ([$leaving, $user] as $restored) {
            $this->assertNotSoftDeleted($restored);
            $this->assertNull($restored->refresh()->anonymized_at);
        }
    }

    public function test_an_account_another_run_is_telling_of_is_not_told_of_twice(): void
    {
        $user = $this->deactivatedLongAgo(told: false);

        $this->whileOpen(
            // What a run does before sending the notice, in the transaction that sends it
            fn () => $this->tellOf($user, Carbon::now()),
            function (): void {
                $sweep = $this->app->make(DeactivatedAccountsInterface::class)->sweep();
                $this->assertSame([0, 0], [$sweep->told, $sweep->anonymized], 'It waits for the other run and gives up.');
            },
        );

        $sweep = $this->app->make(DeactivatedAccountsInterface::class)->sweep();

        $this->assertSame([0, 0, 0, 0], [$sweep->anonymized, $sweep->failed, $sweep->told, $sweep->notTold]);
        Notification::assertNothingSent();
    }

    /** The provider's answer comes in another request: it only sees what is committed (core#1270) */
    public function test_a_warning_that_bounces_before_the_run_goes_on_is_known_to_have_bounced(): void
    {
        $this->sendsRealMails();
        $user = $this->unusedLongAgo();
        $bounced = null;
        Event::listen(NotificationSent::class, function (NotificationSent $event) use ($user, &$bounced): void {
            if ($event->notification instanceof AccountInactivityNotification) {
                $messageId = (string) EmailLogModel::query()->where('recipient', $user->email)->sole()->message_id;
                $this->onTheSecondConnection(function () use ($user, $messageId, &$bounced): void {
                    $this->app->make(EmailLogRepositoryInterface::class)->updateStatusByMessageId($messageId, EmailStatus::Bounced, [$user->email]);
                    $bounced = EmailLogModel::query()->where('message_id', $messageId)->value('status');
                });
            }
        });

        $this->assertGreaterThanOrEqual(1, $this->app->make(InactiveAccountsInterface::class)->sweep()->warned);
        $this->assertSame(EmailStatus::Bounced, $bounced, 'The bounce finds the mail in the log.');

        Carbon::setTestNow(Carbon::now()->addDays(31));
        $sweep = $this->app->make(InactiveAccountsInterface::class)->sweep();

        $this->assertSame([0, 1], [$sweep->deactivated, $sweep->unreachable]);
        $this->assertNotSoftDeleted($user);
    }

    public function test_an_account_another_run_is_warning_is_not_warned_twice(): void
    {
        $this->sendsRealMails();
        $user = $this->unusedLongAgo();
        $second = null;
        Event::listen(NotificationSending::class, function (NotificationSending $event) use (&$second): void {
            if ($event->notification instanceof AccountInactivityNotification && ! $second instanceof InactiveAccountsSweepDTO) {
                $this->onTheSecondConnection(function () use (&$second): void {
                    $second = $this->app->make(InactiveAccountsInterface::class)->sweep();
                });
            }
        });

        $first = $this->app->make(InactiveAccountsInterface::class)->sweep();

        $this->assertInstanceOf(InactiveAccountsSweepDTO::class, $second);
        // It neither waits for the first one, which holds nothing while it sends, nor warns again
        $this->assertSame([1, 0, 0], [$first->warned, $second->warned, $second->notWarned]);
        $this->assertSame(1, EmailLogModel::query()->where('recipient', $user->email)->count());
        $this->assertNotNull(AccountInactivityNoticeModel::query()->findOrFail($user->id)->sent_at);
    }

    /** Setting up fakes the notifications: here whether a mail leaves is what matters */
    private function sendsRealMails(): void
    {
        $this->app->forgetInstance(ChannelManager::class);
        Notification::swap($this->app->make(ChannelManager::class));
        $this->countedSinceBefore = SettingModel::query()->where('key', AccountUse::COUNTED_SINCE)->value('value');
        SettingModel::query()->updateOrCreate(['key' => AccountUse::COUNTED_SINCE], ['value' => '2020-01-01T10:00:00Z']);
        $this->mailsBefore = array_values(EmailLogModel::query()->pluck('id')->all());
    }

    private function unusedLongAgo(): UserModel
    {
        $user = UserModel::factory()->create();
        $this->users[] = $user;
        DB::table('users')->where('id', $user->id)->update(['last_active_at' => Carbon::now()->subYears(5)]);

        return $user->refresh();
    }

    /**
     * @param  Closure(): void  $callback
     */
    private function onTheSecondConnection(Closure $callback): void
    {
        $default = (string) config('database.default');
        DB::setDefaultConnection(self::SECOND);
        DB::connection(self::SECOND)->statement("SET lock_timeout = '300ms'");

        try {
            $callback();
        } finally {
            DB::setDefaultConnection($default);
        }
    }

    private function deactivatedLongAgo(bool $told): UserModel
    {
        // Somebody who would be told
        $this->users[] = UserModel::factory()->admin()->create();
        $user = UserModel::factory()->create();
        $this->users[] = $user;
        DB::table('users')->where('id', $user->id)->update(['deleted_at' => Carbon::now()->subYears(5)]);

        if ($told) {
            $this->tellOf($user, Carbon::now()->subDays(31));
        }

        return UserModel::query()->withTrashed()->findOrFail($user->id);
    }

    private function tellOf(UserModel $user, Carbon $sentAt): void
    {
        $notice = DeactivatedAccountNoticeModel::query()->create(['sent_at' => $sentAt, 'arrived_at' => $sentAt]);
        $this->notices[] = $notice;
        DeactivatedAccountModel::query()->create(['user_id' => (string) $user->id, 'notice_id' => $notice->id, 'erases_at' => $sentAt->copy()->addDays(30)]);
    }

    /**
     * Runs $second on another connection, which gives up soon on a lock, while $first is not
     * committed yet.
     *
     * @param  Closure(): mixed  $first
     * @param  Closure(): void  $second
     */
    private function whileOpen(Closure $first, Closure $second): void
    {
        $default = (string) config('database.default');
        DB::connection($default)->beginTransaction();
        $first();

        DB::setDefaultConnection(self::SECOND);
        DB::connection(self::SECOND)->statement("SET lock_timeout = '300ms'");

        try {
            $second();
        } finally {
            DB::setDefaultConnection($default);
            DB::connection($default)->commit();
        }
    }

    private function assertRestoringWaits(UserModel $user): void
    {
        try {
            $this->restoration()->restore((string) $user->id);
            $this->fail('Restoring did not wait for the account to be anonymized.');
        } catch (QueryException $exception) {
            $this->assertSame('55P03', $exception->getCode(), 'Expected a lock timeout');
            $this->assertStringContainsString('for no key update', $exception->getSql(), 'It waits to read the account, not to save it.');
        }
    }

    private function restoration(): AccountRestorationInterface
    {
        return $this->app->make(AccountRestorationInterface::class);
    }

    private function service(): AccountDeletionInterface
    {
        return $this->app->make(AccountDeletionInterface::class);
    }
}
