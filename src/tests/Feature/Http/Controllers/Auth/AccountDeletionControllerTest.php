<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Controllers\Auth;

use App\Application\Impersonation\Services\ImpersonationServiceInterface;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\Services\PersonalDataSourceRegistryInterface;
use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Application\TwoFactor\Services\TwoFactorServiceInterface;
use App\Domain\Events\UserDeactivated;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Infrastructure\Persistence\Eloquent\Models\ModuleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserTwoFactorModel;
use App\Infrastructure\TwoFactor\TwoFactorSessionSeal;
use App\Notifications\AccountDeletion\AccountDeletionRequestedNotification;
use Illuminate\Auth\Events\Logout;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use RuntimeException;
use Tests\Support\PersonalData\FakePersonalDataSource;
use Tests\Support\PersonalData\OffersPersonalDataSources;
use Tests\Support\Privacy\FakeRetentionPolicy;
use Tests\TestCase;

/**
 * «Darme de baja» (core#1057): the password, the box and a code before anything happens; then the
 * account is out everywhere.
 */
final class AccountDeletionControllerTest extends TestCase
{
    use LazilyRefreshDatabase;
    use OffersPersonalDataSources;

    /** A moment in the middle of a 30-second step */
    private const int NOW = 1_800_000_015;

    private const array VALID = ['current_password' => 'password', 'confirmation' => true];

    protected function setUp(): void
    {
        parent::setUp();

        // The migrations first, under the real clock: some stamp the time, which later test classes compare with now
        DB::table('users')->exists();
        Carbon::setTestNow(Carbon::createFromTimestamp(self::NOW));
        Notification::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_a_guest_reaches_neither(): void
    {
        $this->postJson(route('profile.deletion.preview'))->assertUnauthorized();
        $this->postJson(route('profile.deletion.store'), self::VALID)->assertUnauthorized();
    }

    public function test_the_dialog_is_told_what_it_means(): void
    {
        $this->offerPersonalData(
            new FakePersonalDataSource('members.register', erase: static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::retainedByLaw(Carbon::parse('2033-01-15'), 'Lo pide la ley'), label: 'Libro de socios'),
            new FakePersonalDataSource('board.posts', erase: static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::retainedIndefinitely('La asociación lo conserva sin fecha de fin'), label: 'Cargos'),
            new FakePersonalDataSource('contacts.people', erase: static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::needsReview(Carbon::parse('2033-01-15'), 'Varias personas usan este email', 'Ficha ZETA: hay tres contactos'), label: 'Contactos'),
            new FakePersonalDataSource('directory.cards', erase: static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::needsReview(Carbon::parse('2033-01-15'), 'Un teléfono está junto a otros', restErased: true), label: 'Agenda'),
            new FakePersonalDataSource('transparency.board', erase: static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::retainedAtLeastUntil(Carbon::parse('2031-06-30'), 'El cargo sigue vigente'), label: 'Junta directiva'),
        );
        DB::table('uninstalled_modules')->insert(['name' => 'old-board', 'display_name' => 'Tablón antiguo', 'uninstalled_at' => now()]);
        ModuleModel::factory()->disabled()->create(['name' => 'surveys', 'display_name' => 'Encuestas', 'installed_at' => now()]);
        $this->app->make(PersonalDataSourceRegistryInterface::class)->markUndeclared('inventory');
        $user = UserModel::factory()->create();

        $response = $this->actingAs($user)->postJson(route('profile.deletion.preview'))->assertOk();

        $response->assertExactJson([
            'dueAt' => Carbon::createFromTimestamp(self::NOW)->addDays(14)->setTimezone(config('app.display_timezone'))->toIso8601String(),
            'retained' => [
                ['label' => 'Cargos', 'until' => null, 'atLeast' => false, 'restErased' => false, 'reason' => 'La asociación lo conserva sin fecha de fin'],
                ['label' => 'Contactos', 'until' => '2033-01-15', 'atLeast' => false, 'restErased' => false, 'reason' => 'Varias personas usan este email'],
                ['label' => 'Agenda', 'until' => '2033-01-15', 'atLeast' => false, 'restErased' => true, 'reason' => 'Un teléfono está junto a otros'],
                ['label' => 'Libro de socios', 'until' => '2033-01-15', 'atLeast' => false, 'restErased' => false, 'reason' => 'Lo pide la ley'],
                ['label' => 'Junta directiva', 'until' => '2031-06-30', 'atLeast' => true, 'restErased' => false, 'reason' => 'El cargo sigue vigente'],
            ],
            'inactiveModules' => ['Encuestas'],
            'undeclaredModules' => ['inventory'],
            'uninstalledModules' => ['Tablón antiguo'],
            'associationMember' => false,
        ]);
        $this->assertStringNotContainsString('ZETA', (string) $response->getContent(), 'Only whoever answers a request reads that note.');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertNotSoftDeleted($user);
    }

    public function test_the_preview_is_never_a_get_and_has_its_own_limit(): void
    {
        $this->actingAs(UserModel::factory()->create());
        $this->getJson(route('profile.deletion.preview'))->assertMethodNotAllowed();

        for ($opened = 0; $opened < 6; $opened++) {
            $this->postJson(route('profile.deletion.preview'))->assertOk();
        }

        $this->postJson(route('profile.deletion.preview'))->assertTooManyRequests();
        // Looking never spends the attempts of confirming
        $this->postJson(route('profile.deletion.store'), self::VALID)->assertOk();
    }

    public function test_what_was_shown_is_checked_again_when_confirming(): void
    {
        $user = UserModel::factory()->create();
        $this->actingAs($user)->postJson(route('profile.deletion.preview'))->assertOk();
        $this->offerPersonalData(new FakePersonalDataSource('forum.posts', erase: static fn (): never => throw new RuntimeException('down')));
        $this->app->make('router')->getRoutes()->getByName('profile.deletion.store')?->flushController();

        $this->postJson(route('profile.deletion.store'), self::VALID)->assertStatus(503)->assertJson(['reason' => 'personal_data_unavailable']);

        $this->assertNotSoftDeleted($user);
        $this->assertAuthenticatedAs($user);
    }

    public function test_leaving_deactivates_the_account_and_signs_out(): void
    {
        $user = UserModel::factory()->create();

        $response = $this->actingAs($user)->postJson(route('profile.deletion.store'), self::VALID)->assertOk();

        $this->assertNotNull($response->json('dueAt'));
        $this->assertSoftDeleted($user);
        $this->assertGuest();
        Notification::assertSentTo($user, AccountDeletionRequestedNotification::class);
        $this->app->make('auth')->forgetGuards();
        $this->get(route('profile.show'))->assertRedirect(route('login'));
        // The password no longer opens it
        $this->post(route('login'), ['email' => $user->email, 'password' => 'password'])->assertSessionHasErrors();
        $this->assertGuest();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    #[DataProvider('incomplete')]
    public function test_the_password_and_the_box_are_checked_on_the_server(array $data, string $field): void
    {
        $user = UserModel::factory()->create();

        $this->actingAs($user)->postJson(route('profile.deletion.store'), $data)
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);

        $this->assertNotSoftDeleted($user);
        $this->assertAuthenticatedAs($user);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function incomplete(): iterable
    {
        yield 'no password' => [['confirmation' => true], 'current_password'];
        yield 'wrong password' => [['current_password' => 'not-it', 'confirmation' => true], 'current_password'];
        yield 'no box' => [['current_password' => 'password'], 'confirmation'];
        yield 'box unticked' => [['current_password' => 'password', 'confirmation' => false], 'confirmation'];
    }

    public function test_with_two_factor_on_a_code_is_needed(): void
    {
        [$user, $secret] = $this->userWithTwoFactor();

        foreach ([[], ['code' => ''], ['code' => '000000'], ['code' => 'aaaaa-aaaaa']] as $code) {
            $response = $this->actingAs($user)->postJson(route('profile.deletion.store'), [...self::VALID, ...$code])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('code');
            $this->assertStringNotContainsString('000000', (string) $response->getContent());
        }
        $this->assertNotSoftDeleted($user);

        Carbon::setTestNow(Carbon::createFromTimestamp(self::NOW + 30));
        $this->postJson(route('profile.deletion.store'), [...self::VALID, 'code' => $this->code($secret, 1)])->assertOk();
        $this->assertSoftDeleted($user);
    }

    public function test_a_missing_code_is_asked_for_and_not_said_to_be_wrong(): void
    {
        [$user] = $this->userWithTwoFactor();

        // Turned on in another tab, the dialog did not ask for it
        $this->actingAs($user)->postJson(route('profile.deletion.store'), self::VALID)
            ->assertJsonValidationErrors(['code' => __('account_deletion.validation.code')]);
        $this->assertNotSoftDeleted($user);
    }

    public function test_nothing_uses_up_a_code_before_everything_else_is_right(): void
    {
        [$user, , $recoveryCodes] = $this->userWithTwoFactor();
        $code = ['code' => $recoveryCodes[0]];

        $this->actingAs($user)->postJson(route('profile.deletion.store'), [...self::VALID, 'current_password' => 'not-it', ...$code])
            ->assertJsonValidationErrors('current_password')
            ->assertJsonMissingValidationErrors('code');
        $this->postJson(route('profile.deletion.store'), ['current_password' => 'password', ...$code])->assertJsonValidationErrors('confirmation');
        DB::table('settings')->insert(['id' => (string) Str::uuid(), 'key' => 'privacy_retention', 'value' => 'broken']);
        $this->postJson(route('profile.deletion.store'), [...self::VALID, ...$code])->assertStatus(503);

        $this->assertCount(8, UserTwoFactorModel::query()->findOrFail($user->id)->recovery_codes ?? []);
        $this->assertNotSoftDeleted($user);
    }

    public function test_attempts_share_the_limit_of_the_two_factor_routes(): void
    {
        $user = UserModel::factory()->create();
        $this->actingAs($user);

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->postJson(route('profile.deletion.store'), ['current_password' => 'not-it'])->assertUnprocessable();
            $this->postJson(route('profile.two-factor.begin'), ['current_password' => 'not-it'])->assertUnprocessable();
        }

        $this->postJson(route('profile.deletion.store'), self::VALID)->assertTooManyRequests();
        $this->assertNotSoftDeleted($user);
    }

    public function test_the_only_administrator_is_told_what_to_do_first(): void
    {
        app()->setLocale('es');
        $admin = UserModel::factory()->admin()->create();

        foreach ([$this->actingAs($admin)->postJson(route('profile.deletion.preview')), $this->postJson(route('profile.deletion.store'), self::VALID)] as $response) {
            $response->assertConflict()->assertJson(['reason' => 'last_administrator']);
        }

        $this->assertNotSoftDeleted($admin);
        $this->assertAuthenticatedAs($admin);
    }

    public function test_it_is_refused_when_the_period_cannot_be_read(): void
    {
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::failing());
        $user = UserModel::factory()->create();

        $this->actingAs($user)->postJson(route('profile.deletion.preview'))->assertStatus(503)->assertJson(['reason' => 'grace_period_unavailable']);
        $this->postJson(route('profile.deletion.store'), self::VALID)->assertStatus(503);
        $this->assertNotSoftDeleted($user);
    }

    public function test_what_fails_once_it_is_done_never_looks_like_a_failure(): void
    {
        Event::listen([UserDeactivated::class, Logout::class], static fn (): never => throw new RuntimeException('listener down'));
        $user = UserModel::factory()->create();

        $this->actingAs($user)->postJson(route('profile.deletion.store'), self::VALID)->assertOk()->assertJson(['mailed' => true]);

        $this->assertSoftDeleted($user);
        Notification::assertSentTo($user, AccountDeletionRequestedNotification::class);
        $this->app->make('auth')->forgetGuards();
        $this->assertGuest();
    }

    public function test_a_session_store_that_fails_once_it_is_done_never_looks_like_a_failure(): void
    {
        Session::extend('undestroyable', static fn (): ArraySessionHandler => new class(120) extends ArraySessionHandler
        {
            public function destroy($sessionId): bool
            {
                throw new RuntimeException('store down');
            }
        });
        config(['session.driver' => 'undestroyable']);
        $log = Log::spy();
        $user = UserModel::factory()->create();

        $this->actingAs($user)->postJson(route('profile.deletion.store'), self::VALID)->assertOk()->assertJson(['mailed' => true]);

        $this->assertSoftDeleted($user);
        $log->shouldHaveReceived('error')->withArgs(static fn (string $message, array $context = []): bool => str_contains($message, 'after asking for an account deletion')
            && $context === ['user_id' => (string) $user->id, 'exception' => RuntimeException::class])->atLeast()->once();
    }

    public function test_it_says_when_the_mail_could_not_be_sent(): void
    {
        $user = UserModel::factory()->create();
        Notification::shouldReceive('send')->andThrow(new RuntimeException('queue down'));

        $this->actingAs($user)->postJson(route('profile.deletion.store'), self::VALID)->assertOk()->assertJson(['mailed' => false]);

        $this->assertSoftDeleted($user);
    }

    public function test_an_account_that_must_verify_its_email_is_refused(): void
    {
        $this->app->make(SettingsServiceInterface::class)->set('auth_email_verification_required', '1');
        $user = UserModel::factory()->unverified()->create();
        $this->actingAs($user);

        foreach (['profile.deletion.preview', 'profile.deletion.store'] as $route) {
            $this->postJson(route($route), self::VALID)->assertForbidden()->assertJson(['error' => 'email_verification_required']);
        }

        $this->assertNotSoftDeleted($user);
    }

    #[DataProvider('modes')]
    public function test_nothing_while_impersonating(ImpersonationMode $mode): void
    {
        $admin = UserModel::factory()->admin()->create();
        $target = UserModel::factory()->create();
        $this->actingAs($admin);
        $this->app->make(ImpersonationServiceInterface::class)->start($admin->refresh(), $target, $mode);

        $this->postJson(route('profile.deletion.preview'))->assertForbidden();
        $this->postJson(route('profile.deletion.store'), self::VALID)->assertForbidden();

        $this->assertNotSoftDeleted($target);
        $this->assertNotSoftDeleted($admin);
        Notification::assertNothingSent();
    }

    /**
     * @return iterable<string, array{ImpersonationMode}>
     */
    public static function modes(): iterable
    {
        yield 'read only' => [ImpersonationMode::ReadOnly];
        yield 'simulate' => [ImpersonationMode::Simulate];
    }

    /**
     * @return array{UserModel, string, list<string>}
     */
    private function userWithTwoFactor(): array
    {
        $user = UserModel::factory()->create();
        $service = $this->app->make(TwoFactorServiceInterface::class);
        $setup = $service->beginSetup((string) $user->id);
        $codes = $service->confirmSetup((string) $user->id, $this->code($setup->secret));
        $user->refresh();

        // The session passed the challenge, as after a real sign-in
        $this->withSession([TwoFactorSessionSeal::SESSION_KEY => $user->getAttribute('session_seal')]);

        return [$user, $setup->secret, $codes];
    }

    private function code(string $secret, int $steps = 0): string
    {
        return (new Google2FA)->oathTotp($secret, intdiv(self::NOW, 30) + $steps);
    }
}
