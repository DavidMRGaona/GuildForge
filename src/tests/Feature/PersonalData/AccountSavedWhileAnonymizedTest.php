<?php

declare(strict_types=1);

namespace Tests\Feature\PersonalData;

use App\Application\Services\AuthServiceInterface;
use App\Application\Services\UserServiceInterface;
use App\Domain\Events\UserEmailVerified;
use App\Domain\Events\UserPasswordChanged;
use App\Domain\Events\UserProfileUpdated;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * An account anonymized while the person was changing it never gets anything of them back (core#1192).
 */
final class AccountSavedWhileAnonymizedTest extends TestCase
{
    use LazilyRefreshDatabase;

    /**
     * @param  Closure(AuthServiceInterface, UserModel): bool  $change
     */
    #[DataProvider('changes')]
    public function test_an_account_anonymized_meanwhile_gets_nothing_back(Closure $change): void
    {
        $user = $this->account();
        $erased = null;
        // The erasure gets in as soon as the change has read the account for the first time
        UserModel::retrieved(function (UserModel $read) use ($user, &$erased): void {
            if ($erased === null && $read->is($user)) {
                $erased = [];
                app(UserServiceInterface::class)->anonymize($user->id);
                $erased = $this->row($user);
            }
        });
        Event::fake([UserEmailVerified::class, UserPasswordChanged::class, UserProfileUpdated::class]);

        $this->assertFalse($change(app(AuthServiceInterface::class), $user));

        $row = $this->row($user);
        $this->assertNotNull($row['anonymized_at']);
        $this->assertSame($erased, $row);
        Event::assertNotDispatched(UserEmailVerified::class);
        Event::assertNotDispatched(UserPasswordChanged::class);
        Event::assertNotDispatched(UserProfileUpdated::class);
    }

    /**
     * @param  Closure(AuthServiceInterface, UserModel): bool  $change
     */
    #[DataProvider('changes')]
    public function test_the_row_is_held_before_it_is_changed(Closure $change): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('SQLite has no row locks.');
        }

        $user = $this->account();
        $queries = [];
        DB::listen(static function ($query) use (&$queries): void {
            $queries[] = match (true) {
                str_contains($query->sql, 'from "users"') && str_ends_with($query->sql, 'for no key update') => 'hold',
                str_starts_with($query->sql, 'select * from "users"') => 'read',
                str_starts_with($query->sql, 'update "users"') => 'save',
                default => null,
            };
        });

        $this->assertTrue($change(app(AuthServiceInterface::class), $user));

        $this->assertMatchesRegularExpression('/hold read save/', implode(' ', array_filter($queries)));
    }

    /**
     * The password broker says the link was good whatever happened to the account meanwhile (core#1058).
     */
    public function test_a_password_set_with_a_link_is_announced_only_once_saved(): void
    {
        Event::fake([UserPasswordChanged::class]);
        $auth = app(AuthServiceInterface::class);
        $user = $this->account();

        $this->assertTrue($auth->resetPassword(Password::createToken($user), 'ana@example.com', 'another-password'));
        Event::assertDispatchedTimes(UserPasswordChanged::class, 1);
        Event::assertDispatched(static fn (UserPasswordChanged $event): bool => $event->userId === (string) $user->id);

        // It leaves right after the broker has read it
        $token = Password::createToken($user);
        $gone = false;
        UserModel::retrieved(static function (UserModel $read) use ($user, &$gone): void {
            if (! $gone && $read->is($user)) {
                $gone = true;
                UserModel::query()->whereKey($user->id)->toBase()->update(['deleted_at' => now()]);
            }
        });

        $this->assertFalse($auth->resetPassword($token, 'ana@example.com', 'a-third-password'));
        $this->assertTrue($gone);
        Event::assertDispatchedTimes(UserPasswordChanged::class, 1);
    }

    /**
     * @return iterable<string, array{Closure(AuthServiceInterface, UserModel): bool}>
     */
    public static function changes(): iterable
    {
        yield 'verifying the address' => [
            static fn (AuthServiceInterface $auth, UserModel $user): bool => $auth->verifyEmail($user->id, sha1('ana@example.com')),
        ];
        yield 'verifying a new address' => [
            static fn (AuthServiceInterface $auth, UserModel $user): bool => $auth->verifyPendingEmail($user->id, sha1('new@example.com')),
        ];
        yield 'choosing a public name' => [
            static fn (AuthServiceInterface $auth, UserModel $user): bool => $auth->choosePublicName($user->id, 'Ana García'),
        ];
        yield 'changing the password' => [
            static fn (AuthServiceInterface $auth, UserModel $user): bool => $auth->changePassword($user->id, 'password', 'another-password'),
        ];
        yield 'resetting the password' => [
            static fn (AuthServiceInterface $auth, UserModel $user): bool => $auth->resetPassword(Password::createToken($user), 'ana@example.com', 'another-password'),
        ];
    }

    #[DataProvider('links')]
    public function test_the_link_of_an_account_that_is_gone_says_it_does_not_work(string $route, string $address, string $page, string $message): void
    {
        $user = $this->account();
        $this->actingAs($user);
        UserModel::query()->whereKey($user->id)->toBase()->update(['deleted_at' => now()]);

        $this->get(URL::temporarySignedRoute($route, now()->addHour(), ['id' => $user->id, 'hash' => sha1($address)]))
            ->assertRedirect(route($page))
            ->assertSessionHas('error', __($message));

        $row = $this->row($user);
        $this->assertSame('ana@example.com', $row['email']);
        $this->assertNull($row['email_verified_at']);
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function links(): iterable
    {
        yield 'the address' => ['verification.verify', 'ana@example.com', 'verification.notice', 'auth.verification_failed'];
        yield 'a new address' => ['verification.pending-email', 'new@example.com', 'profile.show', 'auth.email_change_verification_failed'];
    }

    private function account(): UserModel
    {
        return UserModel::factory()->unverified()->create([
            'display_name' => null,
            'email' => 'ana@example.com',
            'pending_email' => 'new@example.com',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(UserModel $user): array
    {
        return (array) DB::table('users')->where('id', $user->id)->first();
    }
}
