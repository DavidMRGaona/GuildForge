<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Controllers\Auth;

use App\Application\Impersonation\Services\ImpersonationServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Application\TwoFactor\Services\SecondFactorProof;
use App\Application\TwoFactor\Services\TwoFactorServiceInterface;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Domain\TwoFactor\Exceptions\TwoFactorUnavailableException;
use App\Http\Middleware\EnsureEmailIsVerifiedWhenRequired;
use App\Http\Middleware\HandleInertiaRequests;
use App\Infrastructure\Persistence\Eloquent\Models\PermissionModel;
use App\Infrastructure\Persistence\Eloquent\Models\PersonalDataExportModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\Exports\DataExportFiles;
use App\Infrastructure\PersonalData\Exports\DataExportLinks;
use App\Infrastructure\TwoFactor\TwoFactorSessionSeal;
use App\Notifications\PersonalData\DataExportRequestedNotification;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\PersonalData\PreparesDataExports;
use Tests\TestCase;

/**
 * «Descargar mis datos» from the account settings (core#1058): what must be proved to ask for a copy
 * and who gets the file. For anybody but its owner, a copy does not exist.
 */
final class DataExportControllerTest extends TestCase
{
    use LazilyRefreshDatabase;
    use PreparesDataExports;

    /** The middle of the previous 30-second step */
    private int $now;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('es');
        $this->now = intdiv(time(), 30) * 30 - 15;
        Carbon::setTestNow(Carbon::createFromTimestamp($this->now));
        Notification::fake();
        $this->useDataExportsDisk();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // Asking

    public function test_a_guest_cannot_ask(): void
    {
        $this->postJson(route('profile.data-export.store'), ['current_password' => 'password'])->assertUnauthorized();
    }

    public function test_asking_takes_the_password(): void
    {
        $user = UserModel::factory()->create();

        $this->ask($user, ['current_password' => 'not-it'])->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->ask($user, [])->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->assertSame(0, PersonalDataExportModel::query()->count());

        $this->ask($user, ['current_password' => 'password'])->assertNoContent();
        $this->assertSame(1, PersonalDataExportModel::query()->count());
    }

    public function test_with_two_factor_on_it_takes_a_code_too(): void
    {
        $user = UserModel::factory()->create();
        [$secret] = $this->enable($user);

        $this->ask($user, ['current_password' => 'password'])->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->ask($user, ['current_password' => 'password', 'code' => '000000'])->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->assertSame(0, PersonalDataExportModel::query()->count());

        $this->ask($user, ['current_password' => 'password', 'code' => $this->code($secret, 1)])->assertNoContent();
    }

    public function test_a_wrong_password_uses_up_no_code(): void
    {
        $user = UserModel::factory()->create();
        [, $codes] = $this->enable($user);

        $this->ask($user, ['current_password' => 'not-it', 'code' => $codes[0]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('current_password')
            ->assertJsonMissingValidationErrors('code');
        $this->assertSame(8, $this->twoFactor()->status((string) $user->id)->recoveryCodesRemaining);

        $this->ask($user, ['current_password' => 'password', 'code' => $codes[0]])->assertNoContent();
        $this->assertSame(7, $this->twoFactor()->status((string) $user->id)->recoveryCodesRemaining);
    }

    public function test_asking_too_soon_uses_up_no_code_and_says_when(): void
    {
        $user = UserModel::factory()->create();
        $this->readyExport($user);
        [, $codes] = $this->enable($user);

        $answer = $this->ask($user, ['current_password' => 'password', 'code' => $codes[0]])->assertConflict();

        $this->assertSame('too_soon', $answer->json('reason'));
        $this->assertStringContainsString('a partir del', (string) $answer->json('message'));
        $this->assertSame(8, $this->twoFactor()->status((string) $user->id)->recoveryCodesRemaining);
    }

    /**
     * The password given is checked against the account as it was read when the request came in. Changed
     * right after, the copy must not be tied to the new one: nothing would take it away.
     */
    public function test_a_password_changed_meanwhile_refuses_and_uses_up_no_code(): void
    {
        $user = UserModel::factory()->create();
        [, $codes] = $this->enable($user);
        $asking = $this->asSealed($user);
        UserModel::query()->whereKey($user->id)->toBase()->update(['password' => Hash::make('another-password-1')]);

        $asking->postJson(route('profile.data-export.store'), ['current_password' => 'password', 'code' => $codes[0]])
            ->assertConflict()
            ->assertExactJson(['message' => 'Tu contraseña ha cambiado mientras pedías la copia. Vuelve a pedirla con la nueva.', 'reason' => 'password_changed']);

        $this->assertSame(0, PersonalDataExportModel::query()->count());
        $this->assertSame(8, $this->twoFactor()->status((string) $user->id)->recoveryCodesRemaining);
        Notification::assertNotSentTo($user, DataExportRequestedNotification::class);
    }

    public function test_not_knowing_whether_a_code_is_needed_refuses(): void
    {
        $twoFactor = Mockery::mock(TwoFactorServiceInterface::class);
        $twoFactor->shouldReceive('isEnabled')->andThrow(new TwoFactorUnavailableException);
        $user = UserModel::factory()->create();
        $this->app->bind(SecondFactorProof::class, static fn (): SecondFactorProof => new SecondFactorProof($twoFactor));

        $this->ask($user, ['current_password' => 'password'])->assertServiceUnavailable();
        $this->assertSame(0, PersonalDataExportModel::query()->count());
    }

    public function test_it_shares_the_limit_of_the_two_factor_routes(): void
    {
        $user = UserModel::factory()->create();

        for ($i = 0; $i < 3; $i++) {
            $this->actingAs($user)->postJson(route('profile.two-factor.begin'), ['current_password' => 'not-it'])->assertUnprocessable();
            $this->ask($user, ['current_password' => 'not-it'])->assertUnprocessable();
        }

        $this->ask($user, ['current_password' => 'password'])->assertTooManyRequests();
        $this->ask(UserModel::factory()->create(), ['current_password' => 'password'])->assertNoContent();
    }

    public function test_the_code_never_comes_back_to_the_page(): void
    {
        $user = UserModel::factory()->create();
        $this->enable($user);

        // A plain form, which would flash its input to the session
        $this->asSealed($user)->from('/perfil')
            ->post(route('profile.data-export.store'), ['current_password' => 'not-it', 'code' => 'abcde-fghij'])
            ->assertRedirect('/perfil')
            ->assertSessionHasErrors('current_password');

        $this->assertArrayNotHasKey('code', (array) session()->getOldInput());
        $this->assertArrayNotHasKey('current_password', (array) session()->getOldInput());
    }

    // Downloading

    public function test_the_owner_downloads_the_file(): void
    {
        $user = UserModel::factory()->create();
        $export = $this->readyExport($user);

        $response = $this->actingAs($user)->get($this->link($export))->assertOk();

        $this->assertSame(Storage::disk(DataExportFiles::DISK)->get((string) $export->file), $response->streamedContent());
        $this->assertSame('application/zip', $response->headers->get('Content-Type'));
        $this->assertMatchesRegularExpression('/^attachment; filename=mis-datos-\d{4}-\d{2}-\d{2}\.zip$/', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertSame('noindex, nofollow', $response->headers->get('X-Robots-Tag'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame((string) Storage::disk(DataExportFiles::DISK)->size((string) $export->file), $response->headers->get('Content-Length'));
    }

    public function test_a_guest_is_sent_to_sign_in_whether_it_exists_or_not(): void
    {
        $export = $this->readyExport(UserModel::factory()->create());

        $this->get($this->link($export))->assertRedirect(route('login'));
        $this->get(DataExportLinks::download((string) Str::uuid(), now()->addDay()))->assertRedirect(route('login'));
    }

    /**
     * The link of the mail opened signed out: signing in is an Inertia visit, which follows the redirect
     * here and cannot take a file. It lands on the page with the copy, whatever the address was.
     */
    public function test_signing_in_from_the_mail_lands_on_the_page_with_the_copy(): void
    {
        $user = UserModel::factory()->create();
        $export = $this->readyExport($user);
        $version = (string) $this->app->make(HandleInertiaRequests::class)->version(request());
        $inertia = ['X-Inertia' => 'true', 'X-Inertia-Version' => $version, 'X-Requested-With' => 'XMLHttpRequest'];

        foreach ([$this->link($export), DataExportLinks::download((string) Str::uuid(), now()->addDay())] as $link) {
            $this->actingAs($user)->get($link, $inertia)->assertRedirect(route('profile.show'));
        }
    }

    public function test_for_anybody_else_it_does_not_exist(): void
    {
        $owner = UserModel::factory()->create();
        $export = $this->readyExport($owner);
        $other = UserModel::factory()->create();
        $admin = UserModel::factory()->admin()->create();
        $expiry = now()->addDay();

        $unknown = $this->actingAs($other)->get(DataExportLinks::download((string) Str::uuid(), $expiry))->assertNotFound();

        $answers = [
            'somebody else' => $this->actingAs($other)->get($this->link($export)),
            'an administrator' => $this->actingAs($admin)->get($this->link($export)),
            'the owner without a signature' => $this->actingAs($owner)->get(route('profile.data-export.download', ['export' => $export->id])),
            'the owner with another signature' => $this->actingAs($owner)->get($this->link($export).'0'),
            'a malformed id' => $this->actingAs($owner)->get(DataExportLinks::download('not-an-id', $expiry)),
        ];

        foreach ($answers as $who => $answer) {
            $this->assertSame(404, $answer->getStatusCode(), $who);
            $this->assertSame($this->comparable($unknown), $this->comparable($answer), $who);
        }
    }

    public function test_it_stops_working_when_it_expires_even_before_the_cleaning(): void
    {
        $user = UserModel::factory()->create();
        $export = $this->readyExport($user);
        $link = $this->link($export);

        Carbon::setTestNow($export->expires_at?->copy()->addSecond());

        $this->actingAs($user)->get($link)->assertNotFound();
        // Not even with a signature made to last longer
        $this->get(DataExportLinks::download($export->id, now()->addDay()))->assertNotFound();
    }

    public function test_a_file_the_server_lost_is_said_plainly(): void
    {
        $user = UserModel::factory()->create();
        $export = $this->readyExport($user);
        Storage::disk(DataExportFiles::DISK)->delete((string) $export->file);

        $this->actingAs($user)->get($this->link($export))
            ->assertRedirect(route('profile.show'))
            ->assertSessionHas('error', 'La copia de tus datos ya no está en el servidor. Puedes pedir otra desde aquí.');
    }

    // The page

    public function test_the_page_of_somebody_who_never_asked_offers_it(): void
    {
        $this->actingAs(UserModel::factory()->create())->get(route('profile.show'))->assertInertia(fn (Assert $page) => $page
            ->where('dataExport.status', null)
            ->where('dataExport.copy', null)
            ->where('dataExport.availableAt', null)
            ->where('dataExport.missingModules', [])
            ->where('dataExport.undeclaredModules', []));
    }

    public function test_the_page_knows_how_it_went_and_links_the_copy(): void
    {
        $user = UserModel::factory()->create();
        $this->withInactiveModules(['surveys']);
        $this->withUndeclaredModules('tournaments', 'surveys');
        $export = $this->readyExport($user);

        $page = $this->actingAs($user)->get(route('profile.show'));
        $page->assertInertia(fn (Assert $inertia) => $inertia
            ->where('dataExport.status', 'ready')
            ->where('dataExport.fileGone', false)
            ->where('dataExport.copy.url', $this->link($export))
            ->where('dataExport.copy.missingModules', ['surveys'])
            ->where('dataExport.copy.undeclaredModules', ['tournaments'])
            ->where('dataExport.missingModules', ['surveys'])
            ->where('dataExport.undeclaredModules', ['tournaments']));
        $this->assertStringNotContainsString((string) $export->file, (string) $page->getContent());
    }

    // Closed site and unverified accounts

    public function test_an_account_that_must_verify_its_email_neither_asks_nor_downloads(): void
    {
        // The migration writes it with the real time, which this class sets back: the account would look older
        $this->app->make(SettingsServiceInterface::class)->set('email_verification_enforced_since', '2026-01-01T00:00:00+00:00');
        $user = UserModel::factory()->unverified()->create();
        $export = $this->readyExport($user);
        PersonalDataExportModel::query()->whereKey($export->id)->update(['requested_at' => now()->subDays(2)]);
        $this->app->make(SettingsServiceInterface::class)->set('auth_email_verification_required', '1');

        $this->ask($user, ['current_password' => 'password'])
            ->assertForbidden()
            ->assertJsonPath('error', EnsureEmailIsVerifiedWhenRequired::JSON_ERROR_CODE);
        $this->assertSame(1, PersonalDataExportModel::query()->count());

        // The same whether the copy exists or not
        $this->get($this->link($export))->assertRedirect(route('verification.notice'));
        $this->get(DataExportLinks::download((string) Str::uuid(), now()->addDay()))->assertRedirect(route('verification.notice'));
    }

    public function test_a_site_under_maintenance_neither_takes_requests_nor_hands_copies_over(): void
    {
        $user = UserModel::factory()->create();
        $export = $this->readyExport($user);
        PersonalDataExportModel::query()->whereKey($export->id)->update(['requested_at' => now()->subDays(2)]);
        $settings = $this->app->make(SettingsServiceInterface::class);
        $settings->set('maintenance_enabled', '1');

        $this->ask($user, ['current_password' => 'password'])->assertServiceUnavailable();
        $this->actingAs($user)->get($this->link($export))->assertServiceUnavailable();
        $this->assertSame(1, PersonalDataExportModel::query()->count());

        $settings->set('maintenance_enabled', '0');
        $this->actingAs($user)->get($this->link($export))->assertOk();
    }

    /**
     * Whoever would enter the panel with two-factor authentication on gets «Seguridad» alone then
     * (core#772): not a way to the rest of the account.
     */
    public function test_under_maintenance_somebody_let_in_to_turn_two_factor_on_gets_no_copy(): void
    {
        $role = RoleModel::query()->create(['name' => 'tesoreria', 'display_name' => 'Tesorería', 'requires_two_factor' => true]);
        $role->permissions()->attach(PermissionModel::query()->firstOrCreate(
            ['key' => 'admin.access'],
            ['label' => 'admin.access', 'resource' => 'admin', 'action' => 'access'],
        )->id);
        $user = UserModel::factory()->create();
        $user->roles()->attach($role->id);
        $export = $this->readyExport($user);
        PersonalDataExportModel::query()->whereKey($export->id)->update(['requested_at' => now()->subDays(2)]);
        $this->app->make(SettingsServiceInterface::class)->set('maintenance_enabled', '1');

        $this->actingAs($user)->get(route('profile.show', ['tab' => 'seguridad']))
            ->assertInertia(static fn (Assert $page) => $page->where('securityOnly', true)->missing('dataExport'));
        $this->ask($user, ['current_password' => 'password'])->assertServiceUnavailable();
        $this->actingAs($user)->get($this->link($export))->assertServiceUnavailable();
        $this->assertSame(1, PersonalDataExportModel::query()->count());
    }

    // Impersonating

    /**
     * @return iterable<string, array{ImpersonationMode}>
     */
    public static function modes(): iterable
    {
        yield 'only looking' => [ImpersonationMode::ReadOnly];
        yield 'simulating' => [ImpersonationMode::Simulate];
    }

    #[DataProvider('modes')]
    public function test_an_administrator_impersonating_cannot_ask_nor_learn_the_password(ImpersonationMode $mode): void
    {
        $target = UserModel::factory()->create();
        $this->impersonate($target, $mode);

        foreach (['password', 'not-it'] as $password) {
            $this->postJson(route('profile.data-export.store'), ['current_password' => $password])
                ->assertForbidden()
                ->assertJsonMissingValidationErrors('current_password');
        }

        $this->assertSame(0, PersonalDataExportModel::query()->count());
        Notification::assertNothingSent();
    }

    #[DataProvider('modes')]
    public function test_an_administrator_impersonating_neither_downloads_nor_sees_one(ImpersonationMode $mode): void
    {
        $target = UserModel::factory()->create();
        $export = $this->readyExport($target);
        $this->impersonate($target, $mode);

        $answer = $this->get($this->link($export))->assertNotFound();
        $unknown = $this->get(DataExportLinks::download((string) Str::uuid(), now()->addDay()))->assertNotFound();
        $this->assertSame($this->comparable($unknown), $this->comparable($answer));
        $this->get(route('profile.show'))->assertInertia(fn (Assert $page) => $page->where('dataExport', null));
    }

    /**
     * @param  array<string, string>  $body
     * @return TestResponse<Response>
     */
    private function ask(UserModel $user, array $body): TestResponse
    {
        return $this->asSealed($user)->postJson(route('profile.data-export.store'), $body);
    }

    private function link(PersonalDataExportModel $export): string
    {
        $this->assertNotNull($export->expires_at);

        return DataExportLinks::download($export->id, $export->expires_at);
    }

    /**
     * What a visitor could tell two answers apart by, without what changes on every request.
     *
     * @param  TestResponse<Response>  $response
     * @return array<string, mixed>
     */
    private function comparable(TestResponse $response): array
    {
        $headers = $response->headers->all();
        unset($headers['set-cookie'], $headers['date'], $headers['content-security-policy']);
        ksort($headers);

        $body = (string) preg_replace(['/nonce="[^"]*"/', '/csrf-token" content="[^"]*"/', '#/perfil/mis-datos/[^"\s<]*#'], '', (string) $response->getContent());

        return ['headers' => $headers, 'body' => $body];
    }

    private function twoFactor(): TwoFactorServiceInterface
    {
        return $this->app->make(TwoFactorServiceInterface::class);
    }

    /**
     * @return array{string, list<string>}
     */
    private function enable(UserModel $user): array
    {
        $setup = $this->twoFactor()->beginSetup((string) $user->id);

        return [$setup->secret, $this->twoFactor()->confirmSetup((string) $user->id, $this->code($setup->secret))];
    }

    private function code(string $secret, int $stepOffset = 0): string
    {
        return (new Google2FA)->oathTotp($secret, intdiv($this->now, 30) + $stepOffset);
    }

    private function asSealed(UserModel $user): static
    {
        $fresh = $user->fresh();
        $this->assertNotNull($fresh);

        return $this->actingAs($fresh)->withSession([TwoFactorSessionSeal::SESSION_KEY => (string) $fresh->session_seal]);
    }

    private function impersonate(UserModel $target, ImpersonationMode $mode): void
    {
        $admin = UserModel::factory()->admin()->create()->fresh();
        $this->assertNotNull($admin);
        $this->actingAs($admin);
        $this->app->make(ImpersonationServiceInterface::class)->start($admin, $target, $mode);
    }
}
