<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Controllers\Auth;

use App\Application\DTOs\CreateUserDTO;
use App\Application\Legal\Services\LegalPageVersionsInterface;
use App\Application\Legal\Services\LegalTextStoreInterface;
use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Application\Registration\Services\RegistrationLegalInterface;
use App\Application\Services\AuthServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Registration\Exceptions\TermsNotAcceptedException;
use App\Filament\Resources\UserResource\Pages\CreateUser;
use App\Infrastructure\Persistence\Eloquent\Models\LegalPageVersionModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserProfileModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Livewire\Livewire;
use Mockery;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Privacy\FakeRetentionPolicy;
use Tests\TestCase;

/**
 * Creating an account asks to accept the terms and tells who keeps the data (core#1308).
 */
final class RegisterTermsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string PAGE = 'terminos-y-condiciones';

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    public function test_the_form_asks_only_with_the_terms_published_and_written(): void
    {
        $this->form()->where('termsAsked', false);

        $this->publishTerms('<p></p>');
        $this->form()->where('termsAsked', false);

        $this->publishTerms('<p>Condiciones</p>', published: false);
        $this->form()->where('termsAsked', false);

        $this->publishTerms('<p>Condiciones</p>');
        $this->form()->where('termsAsked', true);
    }

    public function test_without_the_box_there_is_no_account_and_the_error_says_what_is_missing(): void
    {
        $this->publishTerms();

        foreach ([null, false, 'false', '0', 'no', ['1'], ['accepted' => true]] as $value) {
            $this->register(['accept_terms' => $value])->assertSessionHasErrors(['accept_terms' => __('auth.terms_not_accepted')]);
        }
        $this->register()->assertSessionHasErrors('accept_terms');

        $this->assertFalse(UserModel::query()->where('email', 'nuevo@example.com')->exists());
        $this->assertSame(0, LegalPageVersionModel::query()->count(), 'A refused form keeps no version');
    }

    public function test_the_account_is_born_with_the_day_and_the_version_accepted(): void
    {
        $this->freezeSecond();
        $this->publishTerms();

        $this->register(['accept_terms' => true])->assertSessionHasNoErrors()->assertRedirect(route('home'));

        $user = $this->account();
        $this->assertTrue($user->terms_accepted_at?->equalTo(now()));
        $version = LegalPageVersionModel::query()->sole();
        $this->assertSame($version->id, $user->terms_version_id);
        $this->assertStringContainsString('Condiciones', $version->rendered);
        $this->assertTrue(UserProfileModel::query()->whereKey($user->id)->exists());
    }

    public function test_a_text_that_changes_while_the_form_is_filled_in_counts_as_it_is_when_sent(): void
    {
        $this->publishTerms('<p>Antiguas</p>');
        $this->app->make(LegalPageVersionsInterface::class)->versionInForce(self::PAGE);
        $this->form();
        $this->publishTerms('<p>Nuevas</p>');

        $this->register(['accept_terms' => true])->assertRedirect(route('home'));

        $accepted = LegalPageVersionModel::query()->findOrFail($this->account()->terms_version_id);
        $this->assertStringContainsString('Nuevas', $accepted->rendered);
    }

    public function test_terms_published_with_the_form_already_open_are_asked_for(): void
    {
        $this->form()->where('termsAsked', false);
        $this->publishTerms();

        $this->register()->assertSessionHasErrors('accept_terms');

        $this->form()->where('termsAsked', true);
    }

    public function test_with_no_terms_an_odd_value_for_the_box_stops_nobody(): void
    {
        $this->register(['accept_terms' => ['1']])->assertSessionHasNoErrors()->assertRedirect(route('home'));

        $this->assertNull($this->account()->terms_accepted_at);
    }

    public function test_with_no_terms_nothing_is_asked_nor_kept_even_if_the_box_is_sent(): void
    {
        $this->register(['accept_terms' => true])->assertSessionHasNoErrors()->assertRedirect(route('home'));

        $user = $this->account();
        $this->assertNull($user->terms_accepted_at);
        $this->assertNull($user->terms_version_id);
        $this->assertSame(0, LegalPageVersionModel::query()->count());
    }

    public function test_the_version_and_the_day_cannot_be_sent_by_hand(): void
    {
        $this->publishTerms();
        $forged = '0199f0c0-0000-7000-8000-000000000000';

        $this->register(['accept_terms' => true, 'terms_version_id' => $forged, 'terms_accepted_at' => '2020-01-01 00:00:00'])->assertRedirect(route('home'));

        $this->assertNotSame($forged, $this->account()->terms_version_id);
        $this->assertNotSame('2020', $this->account()->terms_accepted_at?->format('Y'));
    }

    public function test_whoever_creates_an_account_through_the_service_must_accept_them_too(): void
    {
        $this->publishTerms();
        $dto = new CreateUserDTO('Nuevo usuario', 'nuevo@example.com', 'secret-password', 'Lady Ana');

        try {
            $this->app->make(AuthServiceInterface::class)->register($dto);
            $this->fail('The service creates no account without the terms accepted');
        } catch (TermsNotAcceptedException) {
            $this->assertFalse(UserModel::query()->where('email', 'nuevo@example.com')->exists());
        }
    }

    public function test_an_account_the_administration_creates_accepted_nothing(): void
    {
        $this->publishTerms();

        RoleModel::query()->firstOrCreate(['name' => 'admin'], ['display_name' => 'Administrator', 'is_protected' => true]);
        $this->actingAs(UserModel::factory()->admin()->create());

        Livewire::test(CreateUser::class)
            ->fillForm(['name' => 'nuevo', 'email' => 'nuevo@example.com', 'password' => 'secret-password'])
            ->call('create')
            ->assertHasNoFormErrors();
        $this->artisanCommand('make:admin-user')
            ->expectsQuestion('What is the username?', 'jefa')
            ->expectsQuestion('What is the email address?', 'jefa@example.com')
            ->expectsQuestion('What is the password?', 'secret-password')
            ->assertSuccessful()
            ->run();

        foreach (['nuevo@example.com', 'jefa@example.com'] as $email) {
            $user = UserModel::query()->where('email', $email)->sole();
            $this->assertNull($user->terms_accepted_at, $email);
            $this->assertNull($user->terms_version_id, $email);
        }
        $this->assertSame(0, LegalPageVersionModel::query()->count());
    }

    public function test_terms_published_between_the_check_of_the_form_and_the_account_are_asked_for(): void
    {
        $legal = Mockery::mock(RegistrationLegalInterface::class);
        $legal->shouldReceive('termsAsked')->twice()->andReturn(false, true);
        $legal->shouldNotReceive('acceptTerms');
        $this->app->instance(RegistrationLegalInterface::class, $legal);

        $this->register()->assertRedirect('/registro')->assertSessionHasErrors(['accept_terms' => __('auth.terms_not_accepted')]);

        $this->assertGuest();
        $this->assertFalse(UserModel::query()->where('email', 'nuevo@example.com')->exists());
    }

    public function test_a_history_that_cannot_be_written_never_closes_the_registration(): void
    {
        $this->publishTerms();
        LegalPageVersionModel::creating(static fn (): never => throw new RuntimeException('The history cannot be written'));

        $this->register(['accept_terms' => true])->assertSessionHasNoErrors()->assertRedirect(route('home'));

        $this->assertNotNull($this->account()->terms_accepted_at);
        $this->assertNull($this->account()->terms_version_id);
        $this->assertSame(0, LegalPageVersionModel::query()->count());
    }

    public function test_a_failure_reading_the_terms_never_closes_the_registration(): void
    {
        $this->publishTerms();
        $this->breakTheTexts();

        $this->form()->where('termsAsked', false)->where('privacyNotice.policyPublished', false);
        $this->register()->assertSessionHasNoErrors()->assertRedirect(route('home'));

        $this->assertNull($this->account()->terms_accepted_at, 'Nothing was asked, so nothing is made up');
    }

    public function test_a_box_already_ticked_when_the_terms_stop_being_readable_keeps_the_day(): void
    {
        $this->publishTerms();
        $this->form()->where('termsAsked', true);
        $this->breakTheTexts();

        $this->register(['accept_terms' => true])->assertSessionHasNoErrors()->assertRedirect(route('home'));

        $this->assertNotNull($this->account()->terms_accepted_at);
        $this->assertNull($this->account()->terms_version_id);
    }

    public function test_when_the_version_cannot_be_known_the_day_is_kept_and_the_log_says_so(): void
    {
        $this->publishTerms('<p>Se borra {{plazo_baja}}</p>');
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::failing());
        $log = Log::spy();

        $this->register(['accept_terms' => true])->assertSessionHasNoErrors()->assertRedirect(route('home'));

        $user = $this->account();
        $this->assertNotNull($user->terms_accepted_at);
        $this->assertNull($user->terms_version_id);
        $log->shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context = []): bool => str_contains($message, 'terms')
            && $context === ['userId' => (string) $user->id, 'reason' => 'unreadable'])->once();
    }

    public function test_the_notice_names_who_keeps_the_data_and_links_the_policy_only_when_published(): void
    {
        $settings = $this->app->make(SettingsServiceInterface::class);
        $settings->set('guild_name', 'Asociación Dados');
        $this->form()->where('privacyNotice', ['controller' => 'Asociación Dados', 'email' => null, 'policyPublished' => false]);

        $settings->set('legal_entity_name', 'Asociación Cultural Dados');
        $settings->set('legal_entity_email', 'hola@example.com');
        $this->form()->where('privacyNotice', ['controller' => 'Asociación Cultural Dados', 'email' => 'hola@example.com', 'policyPublished' => false]);

        $settings->set('legal_entity_dpo_email', 'datos@example.com');
        $settings->set('legal_privacy_content', '<p>Política</p>');
        $settings->set('legal_privacy_published', '1');
        $this->form()->where('privacyNotice', ['controller' => 'Asociación Cultural Dados', 'email' => 'datos@example.com', 'policyPublished' => true]);
    }

    private function publishTerms(string $content = '<p>Condiciones</p>', bool $published = true): void
    {
        $settings = $this->app->make(SettingsServiceInterface::class);
        $settings->set('legal_terms_content', $content);
        $settings->set('legal_terms_published', $published ? '1' : '');
    }

    private function breakTheTexts(): void
    {
        $store = Mockery::mock(LegalTextStoreInterface::class);
        $store->shouldReceive('read')->andThrow(new RuntimeException('The texts cannot be read'));
        $this->app->instance(LegalTextStoreInterface::class, $store);
        // The service of the accounts lives for the whole process here, for one request on a site
        $this->app->forgetInstance(AuthServiceInterface::class);
    }

    private function form(): AssertableInertia
    {
        return AssertableInertia::fromTestResponse($this->get('/registro')->assertOk())->component('Auth/Register');
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return TestResponse<Response>
     */
    private function register(array $extra = []): TestResponse
    {
        return $this->from('/registro')->withoutMiddleware(ThrottleRequests::class)->post('/registro', [
            'name' => 'Nuevo usuario',
            'display_name' => 'Lady Ana',
            'email' => 'nuevo@example.com',
            'password' => 'secret-password',
            'password_confirmation' => 'secret-password',
            ...$extra,
        ]);
    }

    private function account(): UserModel
    {
        return UserModel::query()->where('email', 'nuevo@example.com')->firstOrFail();
    }
}
