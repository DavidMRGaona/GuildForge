<?php

declare(strict_types=1);

namespace Tests\Feature\AccountDeletion;

use App\Application\Impersonation\Services\ImpersonationServiceInterface;
use App\Application\TwoFactor\Services\TwoFactorServiceInterface;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Filament\Auth\PanelLogin;
use App\Filament\Auth\TwoFactorAuthenticationProvider;
use App\Http\Middleware\ApplyImpersonation;
use App\Http\Middleware\EnsureSessionPassedTwoFactor;
use App\Http\Middleware\RecordAccountUse;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Facades\Filament;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\Filament\AdminPanel;
use Tests\TestCase;

/**
 * When an account was last used (core#1060): every sign-in, once a day at most afterwards, never while
 * impersonating, and never at the cost of the request.
 */
final class RecordAccountUseTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string NOW = '2027-01-15 08:00:15';

    private const string PASSWORD = 'correct horse battery staple';

    private const string PAGE = '/_test/account-use';

    protected function setUp(): void
    {
        parent::setUp();

        // The migrations first, under the real clock: some stamp the time, which later test classes compare with now
        DB::table('users')->exists();
        config(['app.display_timezone' => 'Europe/Madrid']);
        $this->at(self::NOW);
        Route::middleware('web')->match(['GET', 'POST'], self::PAGE, static fn (): array => ['user' => Auth::id()]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_signing_in_on_the_site_is_written_down_every_time(): void
    {
        $user = $this->account(lastUse: '2027-01-15 07:00:00');

        $this->post('/iniciar-sesion', ['email' => $user->email, 'password' => self::PASSWORD])->assertRedirect(route('home'));

        $this->assertAuthenticatedAs($user);
        $this->assertLastUse(self::NOW, $user);
    }

    public function test_a_wrong_password_is_no_use(): void
    {
        $user = $this->account();

        $this->post('/iniciar-sesion', ['email' => $user->email, 'password' => 'wrong']);

        $this->assertLastUse(null, $user);
    }

    public function test_with_two_factor_on_it_counts_only_after_the_code(): void
    {
        $user = $this->account();
        $secret = $this->enableTwoFactor($user);

        $this->post('/iniciar-sesion', ['email' => $user->email, 'password' => self::PASSWORD])->assertRedirect('/iniciar-sesion/verificacion');
        $this->assertLastUse(null, $user);

        $this->post('/iniciar-sesion/verificacion', ['code' => $this->nextCode($secret)])->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($user);
        $this->assertLastUse(self::NOW, $user);
    }

    public function test_laravels_remember_cookie_alone_is_no_use_of_an_account_with_two_factor(): void
    {
        $user = $this->account();
        $this->enableTwoFactor($user);
        $user->refresh();

        $this->withCookie(Auth::guard()->getRecallerName(), $user->id.'|'.$user->getRememberToken().'|'.$user->getAuthPassword())
            ->get(self::PAGE);

        $this->assertGuest();
        $this->assertLastUse(null, $user);
    }

    public function test_a_session_brought_back_by_the_remember_cookie_counts(): void
    {
        $user = $this->account();
        $user->forceFill(['remember_token' => str_repeat('a', 60)])->save();

        $this->withCookie(Auth::guard()->getRecallerName(), $user->id.'|'.$user->getRememberToken().'|'.$user->getAuthPassword())
            ->get(self::PAGE)
            ->assertJsonPath('user', $user->id);

        $this->assertLastUse(self::NOW, $user);
    }

    public function test_signing_in_on_the_panel_is_written_down(): void
    {
        Filament::setCurrentPanel(AdminPanel::get());
        $user = $this->account(admin: true);

        Livewire::test(PanelLogin::class)
            ->fillForm(['email' => $user->email, 'password' => self::PASSWORD])
            ->call('authenticate')
            ->assertRedirect();

        $this->assertAuthenticatedAs($user);
        $this->assertLastUse(self::NOW, $user);
    }

    public function test_the_panel_with_two_factor_on_counts_only_after_the_code(): void
    {
        Filament::setCurrentPanel(AdminPanel::get());
        $user = $this->account(admin: true);
        $secret = $this->enableTwoFactor($user);

        $login = Livewire::test(PanelLogin::class)
            ->fillForm(['email' => $user->email, 'password' => self::PASSWORD])
            ->call('authenticate');
        $this->assertGuest();
        $this->assertLastUse(null, $user);

        $login->set('data.multiFactor', [TwoFactorAuthenticationProvider::ID => ['code' => $this->nextCode($secret), 'recovery' => false]])
            ->call('authenticate')
            ->assertHasNoErrors();
        $this->assertAuthenticatedAs($user);
        $this->assertLastUse(self::NOW, $user);
    }

    #[DataProvider('pages')]
    public function test_requests_write_it_down_once_a_day_at_most(bool $panel): void
    {
        $user = $this->account(admin: $panel);
        $page = $panel ? (string) AdminPanel::get()->getUrl() : self::PAGE;
        $updatedAt = $user->updated_at?->toIso8601String();

        $this->open($user, $page);
        $this->assertLastUse(self::NOW, $user);

        // Until midnight for the people who see the site, an hour ahead of the server's day
        $this->at('2027-01-15 22:59:59');
        $this->open($user, $page);
        $this->assertLastUse(self::NOW, $user);

        $this->at('2027-01-15 23:00:00');
        $this->open($user, $page);
        $this->assertLastUse('2027-01-15 23:00:00', $user);
        // Using an account does not change it
        $this->assertSame($updatedAt, $user->refresh()->updated_at?->toIso8601String());
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function pages(): iterable
    {
        yield 'the site' => [false];
        yield 'the panel' => [true];
    }

    public function test_the_same_day_no_request_writes_anything(): void
    {
        $user = $this->account(lastUse: '2027-01-15 07:00:00');

        $this->assertSame(0, $this->countingWrites(fn () => $this->open($user, self::PAGE)));
    }

    public function test_guests_write_nothing(): void
    {
        $user = $this->account();

        $this->getJson(self::PAGE)->assertOk()->assertJsonPath('user', null);

        $this->assertLastUse(null, $user);
    }

    #[DataProvider('impersonationModes')]
    public function test_nothing_is_written_while_impersonating(ImpersonationMode $mode): void
    {
        $admin = $this->account(admin: true);
        $member = $this->account();
        $this->actingAs($admin);
        $this->app->make(ImpersonationServiceInterface::class)->start($admin, $member, $mode);

        // Counted where it is written: the safety net would undo it anyway
        $writes = $this->countingWrites(function () use ($member): void {
            $this->getJson(self::PAGE)->assertOk()->assertJsonPath('user', $member->id);
            $this->get((string) AdminPanel::get()->getUrl());
        });

        $this->assertSame(0, $writes);
        $this->assertLastUse(null, $member);
        $this->assertLastUse(null, $admin);
    }

    #[DataProvider('impersonationModes')]
    public function test_nor_while_viewing_as_roles(ImpersonationMode $mode): void
    {
        $admin = $this->account(admin: true);
        $role = RoleModel::query()->firstOrCreate(['name' => 'socio'], ['display_name' => 'Socio']);
        $this->actingAs($admin);
        $this->app->make(ImpersonationServiceInterface::class)->startWithRoles($admin, [(string) $role->id], $mode);

        $this->assertSame(0, $this->countingWrites(fn () => $this->getJson(self::PAGE)->assertOk()));
        $this->assertLastUse(null, $admin);
    }

    /**
     * @return iterable<string, array{ImpersonationMode}>
     */
    public static function impersonationModes(): iterable
    {
        yield 'only looking' => [ImpersonationMode::ReadOnly];
        yield 'simulating' => [ImpersonationMode::Simulate];
    }

    /** While a deployment has not run its migrations yet, or they failed */
    #[DataProvider('pages')]
    public function test_without_the_column_every_request_is_answered_all_the_same(bool $panel): void
    {
        $user = $this->account(admin: $panel);
        Schema::table('users', static fn (Blueprint $table) => $table->dropColumn('last_active_at'));
        $log = Log::spy();

        $this->open($user, $panel ? (string) AdminPanel::get()->getUrl() : self::PAGE);
        // Told once a day, not on every request
        $this->open($user, $panel ? (string) AdminPanel::get()->getUrl() : self::PAGE);

        $log->shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context = []): bool => $message === 'The last use of an account could not be written down.'
            && array_keys($context) === ['exception'])->once();
    }

    public function test_without_the_column_signing_in_still_works(): void
    {
        $user = $this->account();
        Schema::table('users', static fn (Blueprint $table) => $table->dropColumn('last_active_at'));

        $this->post('/iniciar-sesion', ['email' => $user->email, 'password' => self::PASSWORD])->assertRedirect(route('home'));

        $this->assertAuthenticatedAs($user);
        // The transaction it ran in is still good
        $this->assertTrue(UserModel::query()->whereKey($user->id)->exists());
    }

    public function test_it_runs_after_the_session_was_checked_and_the_impersonation_applied(): void
    {
        $web = $this->app->make(Kernel::class)->getMiddlewareGroups()['web'];
        $position = static fn (string $class, array $stack): int => (int) array_search($class, $stack, true);

        foreach ([$web, AdminPanel::get()->getMiddleware()] as $stack) {
            $this->assertContains(RecordAccountUse::class, $stack);
            $this->assertGreaterThan($position(EnsureSessionPassedTwoFactor::class, $stack), $position(RecordAccountUse::class, $stack));
            $this->assertGreaterThan($position(ApplyImpersonation::class, $stack), $position(RecordAccountUse::class, $stack));
        }
    }

    private function account(bool $admin = false, ?string $lastUse = null): UserModel
    {
        $factory = $admin ? UserModel::factory()->admin() : UserModel::factory();
        $user = $factory->create(['password' => self::PASSWORD]);

        if ($lastUse !== null) {
            DB::table('users')->where('id', $user->id)->update(['last_active_at' => $this->stored($lastUse)]);
        }

        return $user;
    }

    private function open(UserModel $user, string $page): void
    {
        // As each request reads it
        $this->actingAs(UserModel::query()->findOrFail($user->id))->get($page)->assertOk();
    }

    /** The moments of these tests are in UTC, whatever the storage zone */
    private function at(string $utc): void
    {
        Carbon::setTestNow(Carbon::parse($utc, 'UTC')->setTimezone(date_default_timezone_get()));
    }

    private function stored(string $utc): string
    {
        return Carbon::parse($utc, 'UTC')->setTimezone(date_default_timezone_get())->format('Y-m-d H:i:s');
    }

    private function assertLastUse(?string $utc, UserModel $user): void
    {
        $this->assertSame($utc === null ? null : $this->stored($utc), DB::table('users')->where('id', $user->id)->value('last_active_at'));
    }

    private function countingWrites(callable $act): int
    {
        $writes = 0;
        DB::listen(static function ($query) use (&$writes): void {
            $writes += str_contains($query->sql, 'last_active_at') && str_starts_with($query->sql, 'update') ? 1 : 0;
        });
        $act();

        return $writes;
    }

    private function enableTwoFactor(UserModel $user): string
    {
        $service = $this->app->make(TwoFactorServiceInterface::class);
        $secret = $service->beginSetup((string) $user->id)->secret;
        $service->confirmSetup((string) $user->id, (new Google2FA)->oathTotp($secret, intdiv(Carbon::now()->getTimestamp(), 30)));

        return $secret;
    }

    private function nextCode(string $secret): string
    {
        return (new Google2FA)->oathTotp($secret, intdiv(Carbon::now()->getTimestamp(), 30) + 1);
    }
}
