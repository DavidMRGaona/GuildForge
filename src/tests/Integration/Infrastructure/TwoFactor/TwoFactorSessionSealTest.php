<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\TwoFactor;

use App\Application\TwoFactor\Services\TwoFactorServiceInterface;
use App\Application\TwoFactor\Services\TwoFactorSessionSealInterface;
use App\Domain\TwoFactor\Exceptions\TwoFactorUnavailableException;
use App\Domain\TwoFactor\TwoFactorFailure;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\TwoFactor\TwoFactorSessionSeal;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cookie\QueueingFactory as CookieJar;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;
use RuntimeException;
use Tests\TestCase;

/**
 * Only sessions holding the account's current seal stay signed in once it has one (core#768).
 */
final class TwoFactorSessionSealTest extends TestCase
{
    use LazilyRefreshDatabase;

    /**
     * The frozen clock: the middle of the previous 30-second step, so always a moment just past.
     * Never a fixed date: the first test of a process runs the migrations under it, and some of them
     * stamp the time (the email verification cutoff), which later test classes compare with now.
     */
    private int $now;

    protected function setUp(): void
    {
        parent::setUp();

        $this->now = intdiv(time(), 30) * 30 - 15;

        Carbon::setTestNow(Carbon::createFromTimestamp($this->now));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_an_account_that_never_had_a_seal_keeps_every_session(): void
    {
        $user = UserModel::factory()->create();
        $session = $this->newSession();

        $this->assertTrue($this->seal()->passes($session, $user));

        $this->service()->beginSetup((string) $user->id);
        $this->assertTrue($this->seal()->passes($session, $this->fresh($user)));

        $this->seal()->stamp($session, (string) $user->id);
        $this->assertFalse($session->has(TwoFactorSessionSeal::SESSION_KEY));
    }

    public function test_turning_it_on_signs_out_older_sessions_and_keeps_the_current_one(): void
    {
        $user = UserModel::factory()->create();
        $old = $this->newSession();
        $current = $this->newSession();

        $this->enable($user, $current);

        $this->assertFalse($this->seal()->passes($old, $this->fresh($user)));
        $this->assertTrue($this->seal()->passes($current, $this->fresh($user)));
    }

    public function test_turning_it_off_signs_out_older_sessions_too(): void
    {
        $user = UserModel::factory()->create();
        $current = $this->newSession();
        $other = $this->newSession();
        $this->enable($user, $current);
        $this->seal()->stamp($other, (string) $user->id);
        $this->assertTrue($this->seal()->passes($other, $this->fresh($user)));

        $this->service()->disable((string) $user->id, $current);

        // The seal survives turning it off: sessions opened before are out, the one that did it stays
        $this->assertNotNull($this->fresh($user)->session_seal);
        $this->assertFalse($this->seal()->passes($other, $this->fresh($user)));
        $this->assertTrue($this->seal()->passes($current, $this->fresh($user)));
    }

    public function test_stamping_copies_the_current_seal(): void
    {
        $user = UserModel::factory()->create();
        $this->enable($user);
        $session = $this->newSession();

        $this->assertFalse($this->seal()->passes($session, $this->fresh($user)));

        $this->seal()->stamp($session, strtoupper((string) $user->id));
        $this->assertTrue($this->seal()->passes($session, $this->fresh($user)));
    }

    public function test_renewing_rotates_the_seal_and_the_remember_token_only_after_the_commit(): void
    {
        $user = UserModel::factory()->create(['remember_token' => 'old-remember-token']);
        $session = $this->newSession();

        try {
            DB::transaction(function () use ($user, $session): void {
                $this->seal()->renew((string) $user->id, $session);

                throw new RuntimeException('Rolled back');
            });
        } catch (RuntimeException) {
        }

        $this->assertNull($this->fresh($user)->session_seal);
        $this->assertSame('old-remember-token', $this->fresh($user)->getRememberToken());
        $this->assertFalse($session->has(TwoFactorSessionSeal::SESSION_KEY));

        $this->seal()->renew((string) $user->id, $session);

        $seal = (string) $this->fresh($user)->session_seal;
        $this->assertSame(TwoFactorSessionSeal::LENGTH, strlen($seal));
        $this->assertSame($seal, $session->get(TwoFactorSessionSeal::SESSION_KEY));
        $this->assertNotSame('old-remember-token', $this->fresh($user)->getRememberToken());
    }

    public function test_a_seal_from_another_account_does_not_pass(): void
    {
        $user = UserModel::factory()->create();
        $other = UserModel::factory()->create();
        $this->enable($user);
        $this->enable($other);
        $session = $this->newSession();
        $this->seal()->stamp($session, (string) $other->id);

        $this->assertFalse($this->seal()->passes($session, $this->fresh($user)));
    }

    public function test_a_tampered_session_value_does_not_pass(): void
    {
        $user = UserModel::factory()->create();
        $this->enable($user);
        $session = $this->newSession();

        $session->put(TwoFactorSessionSeal::SESSION_KEY, ['not', 'a', 'string']);
        $this->assertFalse($this->seal()->passes($session, $this->fresh($user)));

        $session->put(TwoFactorSessionSeal::SESSION_KEY, '');
        $this->assertFalse($this->seal()->passes($session, $this->fresh($user)));
    }

    public function test_any_owner_is_checked_against_the_stored_seal(): void
    {
        $user = UserModel::factory()->create();
        $this->enable($user);
        $session = $this->newSession();
        $owner = $this->createStub(Authenticatable::class);
        $owner->method('getAuthIdentifier')->willReturn((string) $user->id);

        $this->assertFalse($this->seal()->passes($session, $owner));

        $this->seal()->stamp($session, (string) $user->id);
        $this->assertTrue($this->seal()->passes($session, $owner));
    }

    public function test_a_seal_it_cannot_read_is_unknown_not_a_mismatch(): void
    {
        $log = Log::spy();
        $owner = $this->createStub(Authenticatable::class);
        $owner->method('getAuthIdentifier')->willThrowException(new RuntimeException('Unreadable'));

        try {
            $this->seal()->passes($this->newSession(), $owner);
            $this->fail('Expected the check to refuse without an answer');
        } catch (TwoFactorUnavailableException $exception) {
            $this->assertSame(TwoFactorFailure::Unavailable, $exception->reason);
            $this->assertNull($exception->getPrevious());
        }

        $log->shouldHaveReceived('error')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['exception'] === RuntimeException::class,
        );
    }

    public function test_a_failing_two_factor_lookup_is_unknown_too(): void
    {
        $user = UserModel::factory()->create();
        Schema::drop('user_two_factor');

        $this->expectException(TwoFactorUnavailableException::class);

        $this->seal()->passes($this->newSession(), $this->fresh($user));
    }

    public function test_the_challenge_cookie_needs_the_remember_token_and_says_so(): void
    {
        $log = Log::spy();
        $user = UserModel::factory()->create();
        $this->enable($user);
        UserModel::query()->whereKey($user->id)->update(['remember_token' => null]);

        // Logged with the id as stored, whatever the caller's spelling
        $this->seal()->rememberAfterChallenge('  '.strtoupper((string) $user->id).' ');

        $this->assertNull($this->app->make(CookieJar::class)->queued(TwoFactorSessionSeal::REMEMBER_COOKIE));
        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => str_contains($message, 'no remember token')
                && $context === ['user_id' => (string) $user->id],
        );
    }

    public function test_a_text_that_is_no_uuid_gets_its_own_warning_without_echoing_it(): void
    {
        $log = Log::spy();

        $this->seal()->rememberAfterChallenge('<script>not-an-id');

        $this->assertNull($this->app->make(CookieJar::class)->queued(TwoFactorSessionSeal::REMEMBER_COOKIE));
        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => str_contains($message, 'not an account id')
                && $context === ['user_id' => null],
        );
    }

    public function test_two_factor_on_without_a_seal_keeps_no_session(): void
    {
        $user = UserModel::factory()->create();
        $this->enable($user);
        UserModel::query()->whereKey($user->id)->update(['session_seal' => null]);

        $this->assertFalse($this->seal()->passes($this->newSession(), $this->fresh($user)));
    }

    public function test_the_seal_is_written_with_the_change_and_rolls_back_with_it(): void
    {
        $user = UserModel::factory()->create();
        $setup = $this->service()->beginSetup((string) $user->id);

        try {
            DB::transaction(function () use ($user, $setup): void {
                $this->service()->confirmSetup((string) $user->id, (new Google2FA)->oathTotp($setup->secret, intdiv($this->now, 30)));

                // Inside the same transaction, before any commit
                $this->assertNotNull($this->fresh($user)->session_seal);

                throw new RuntimeException('Rolled back');
            });
        } catch (RuntimeException $exception) {
            $this->assertSame('Rolled back', $exception->getMessage());
        }

        $this->assertNull($this->fresh($user)->session_seal);
        $this->assertFalse($this->service()->isEnabled((string) $user->id));
    }

    public function test_a_failing_clean_up_is_logged_and_keeps_the_change(): void
    {
        $log = Log::spy();
        config(['session.driver' => 'database', 'session.table' => 'missing_sessions_table']);
        $user = UserModel::factory()->create();
        $session = $this->newSession();

        $this->seal()->renew((string) $user->id, $session);

        $seal = (string) $this->fresh($user)->session_seal;
        $this->assertNotSame('', $seal);
        $this->assertTrue($this->seal()->passes($session, $this->fresh($user)));
        $log->shouldHaveReceived('error')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['user_id'] === (string) $user->id
                && ! in_array($seal, $context, true),
        );
    }

    public function test_the_challenge_cookie_is_bound_to_the_account_token_and_seal(): void
    {
        $user = UserModel::factory()->create(['remember_token' => Str::random(60)]);
        $this->enable($user);
        $cookies = $this->app->make(CookieJar::class);

        $this->seal()->rememberAfterChallenge((string) $user->id);
        $cookie = $cookies->queued(TwoFactorSessionSeal::REMEMBER_COOKIE);
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertGreaterThan(time() + 300 * 86400, $cookie->getExpiresTime());
        $value = (string) $cookie->getValue();
        $this->assertStringNotContainsString((string) $this->fresh($user)->session_seal, $value);
        $this->assertStringNotContainsString((string) $this->fresh($user)->getRememberToken(), $value);

        $request = Request::create('/', cookies: [TwoFactorSessionSeal::REMEMBER_COOKIE => $value]);
        $this->assertTrue($this->seal()->rememberedAfterChallenge($request, (string) $user->id));
        $this->assertFalse($this->seal()->rememberedAfterChallenge(Request::create('/'), (string) $user->id));

        // A new remember token alone (signing out everywhere) is enough to invalidate it
        UserModel::query()->whereKey($user->id)->update(['remember_token' => Str::random(60)]);
        $this->assertFalse($this->seal()->rememberedAfterChallenge($request, (string) $user->id));
    }

    private function enable(UserModel $user, ?Store $session = null): void
    {
        $setup = $this->service()->beginSetup((string) $user->id);
        $this->service()->confirmSetup((string) $user->id, (new Google2FA)->oathTotp($setup->secret, intdiv($this->now, 30)), $session);
    }

    private function fresh(UserModel $user): UserModel
    {
        $fresh = $user->fresh();
        $this->assertNotNull($fresh);

        return $fresh;
    }

    private function newSession(): Store
    {
        return new Store('test', new ArraySessionHandler(10), Str::random(40));
    }

    private function seal(): TwoFactorSessionSealInterface
    {
        return $this->app->make(TwoFactorSessionSealInterface::class);
    }

    private function service(): TwoFactorServiceInterface
    {
        return $this->app->make(TwoFactorServiceInterface::class);
    }
}
