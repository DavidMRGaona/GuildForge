<?php

declare(strict_types=1);

namespace Tests\Feature\PersonalData;

use App\Application\Services\AuthServiceInterface;
use App\Application\Services\UserServiceInterface;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A link to reset the password is stored under the account's address, so the row must not outlive the
 * account nor the address (core#1204).
 */
final class PasswordResetLinksTest extends TestCase
{
    use LazilyRefreshDatabase;

    /**
     * @param  Closure(UserModel): mixed  $leave
     */
    #[DataProvider('waysOfLeaving')]
    public function test_the_address_does_not_stay_behind(Closure $leave): void
    {
        $user = UserModel::factory()->create(['email' => 'Ana@example.com', 'pending_email' => 'new@example.com']);
        $other = UserModel::factory()->create(['email' => 'other@example.com']);
        Password::createToken($user);
        Password::createToken($other);

        $leave($user);

        $this->assertSame(['other@example.com'], DB::table('password_reset_tokens')->pluck('email')->all());
    }

    /**
     * @return iterable<string, array{Closure(UserModel): mixed}>
     */
    public static function waysOfLeaving(): iterable
    {
        yield 'anonymized' => [static function (UserModel $user): void {
            app(UserServiceInterface::class)->anonymize($user->id);
        }];
        yield 'deleted for good' => [static function (UserModel $user): void {
            $user->forceDelete();
        }];
        yield 'another address' => [static function (UserModel $user): void {
            self::assertTrue(app(AuthServiceInterface::class)->verifyPendingEmail($user->id, sha1('new@example.com')));
        }];
    }

    public function test_deactivating_or_saving_an_account_keeps_the_link(): void
    {
        $user = UserModel::factory()->create();
        Password::createToken($user);

        $user->update(['name' => 'Ana']);
        $user->delete();

        $this->assertDatabaseCount('password_reset_tokens', 1);
    }

    public function test_expired_links_go_every_day_and_the_rest_stay(): void
    {
        $expired = UserModel::factory()->create();
        $valid = UserModel::factory()->create();
        Password::createToken($expired);
        $this->travel(61)->minutes();
        Password::createToken($valid);

        $this->artisanCommand('auth:clear-resets')->assertSuccessful();

        $this->assertSame([$valid->email], DB::table('password_reset_tokens')->pluck('email')->all());
    }
}
