<?php

declare(strict_types=1);

namespace Tests\Feature\Filament\Pages;

use App\Application\Mail\Services\MailConfigurationServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Filament\Pages\Settings\MailSettings;
use App\Infrastructure\Mail\Providers\DynamicMailServiceProvider;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Forms\Components\Select;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/**
 * With mail set up on the server and nothing saved in the panel, the page shows what is really used and
 * saving it changes nothing (core#1129): it showed SMTP, and saving that left the site sending nowhere.
 */
final class MailSettingsOfTheServerTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string SECRET = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';

    protected function setUp(): void
    {
        parent::setUp();

        $this->startRequest();
        $this->actingAs(UserModel::factory()->admin()->create());
    }

    public function test_saving_the_page_as_it_comes_leaves_mail_as_it_was(): void
    {
        $this->page()->call('save')->assertHasNoFormErrors();
        $this->startRequest();

        $this->assertSame('resend', config('mail.default'));
        $this->assertSame('re_server', config('resend.api_key'));
        $this->assertSame(['address' => 'site@example.com', 'name' => 'Server'], config('mail.from'));
    }

    public function test_it_says_which_service_the_server_uses(): void
    {
        $this->page()
            ->assertFormSet(['mail_driver' => MailSettings::SERVER_DRIVER])
            ->assertSee('La del servidor (Resend)')
            ->assertFormFieldHidden('mail_from_address')
            ->assertFormFieldHidden('mail_smtp_host')
            ->assertFormFieldHidden('mail_resend_api_key');
    }

    public function test_the_notices_of_the_service_the_server_uses_can_be_set_up(): void
    {
        $this->page()
            ->assertFormFieldVisible('mail_resend_webhook_secret')
            ->fillForm(['mail_resend_webhook_secret' => self::SECRET])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(self::SECRET, $this->settings()->getEncrypted('mail_resend_webhook_secret'));
        $this->startRequest();
        $this->assertSame('resend', config('mail.default'));
    }

    public function test_the_choice_of_the_server_can_be_taken_back(): void
    {
        $this->page()->fillForm(['mail_driver' => 'smtp', 'mail_smtp_host' => 'smtp.example.com'])->call('save')->assertHasNoFormErrors();
        $this->startRequest();
        $this->assertSame('smtp', config('mail.default'));

        // The server's is still named, though another one is in use now
        $this->page()
            ->assertFormSet(['mail_driver' => 'smtp'])
            ->fillForm(['mail_driver' => MailSettings::SERVER_DRIVER])
            ->assertSee('La del servidor (Resend)')
            ->call('save')
            ->assertHasNoFormErrors();
        $this->startRequest();

        $this->assertSame('resend', config('mail.default'));
        $this->page()->assertFormSet(['mail_driver' => MailSettings::SERVER_DRIVER]);
    }

    public function test_what_was_taken_back_does_not_stay_in_the_cached_configuration(): void
    {
        $this->page()->fillForm(['mail_driver' => 'smtp', 'mail_smtp_host' => 'smtp.example.com', 'mail_from_address' => 'panel@example.com'])->call('save')->assertHasNoFormErrors();
        // Caching the configuration keeps it as it is after starting, the panel's choices included
        $this->startRequest();
        $this->settings()->set('mail_driver', '');

        (new DynamicMailServiceProvider($this->app))->boot();

        $this->assertSame('resend', config('mail.default'));
        $this->assertSame('site@example.com', config('mail.from.address'));
        $this->assertNotSame('smtp.example.com', config('mail.mailers.smtp.host'));
    }

    public function test_the_fields_of_the_services_not_chosen_keep_what_they_had(): void
    {
        // Never set up: still encrypted by default when it is chosen later
        $this->page()->call('save')->assertHasNoFormErrors();
        $this->page()->fillForm(['mail_driver' => 'smtp'])->assertFormSet(['mail_smtp_encryption' => 'tls', 'mail_smtp_port' => '587']);

        $this->page()
            ->fillForm(['mail_driver' => 'smtp', 'mail_smtp_host' => 'smtp.example.com', 'mail_smtp_password' => 'secret', 'mail_smtp_encryption' => 'ssl'])
            ->call('save')->assertHasNoFormErrors();
        $this->page()->fillForm(['mail_driver' => MailSettings::SERVER_DRIVER])->call('save')->assertHasNoFormErrors();

        $this->assertSame('ssl', $this->settings()->get('mail_smtp_encryption'));
        $this->assertSame('secret', $this->settings()->getEncrypted('mail_smtp_password'));
        $this->startRequest();
        $this->assertSame('resend', config('mail.default'));
    }

    public function test_every_service_offered_can_send(): void
    {
        $this->page()->assertFormFieldExists('mail_driver', static function (Select $field): bool {
            $offered = array_diff(array_keys($field->getOptions()), [MailSettings::SERVER_DRIVER]);

            return $offered !== [] && array_diff($offered, array_keys(config('mail.mailers'))) === [];
        });
    }

    public function test_settings_that_cannot_be_read_leave_what_is_in_use(): void
    {
        $this->page()->fillForm(['mail_driver' => 'smtp', 'mail_smtp_host' => 'smtp.example.com'])->call('save')->assertHasNoFormErrors();
        $this->startRequest();
        $this->mock(SettingsServiceInterface::class)->shouldReceive('get')->andThrow(new RuntimeException('Unavailable'));
        $this->app->forgetInstance(MailConfigurationServiceInterface::class);

        (new DynamicMailServiceProvider($this->app))->boot();

        $this->assertSame('smtp', config('mail.default'));
        $this->assertSame('smtp.example.com', config('mail.mailers.smtp.host'));
    }

    public function test_smtp_needs_its_server(): void
    {
        $this->page()->fillForm(['mail_driver' => 'smtp', 'mail_smtp_host' => ''])->call('save')->assertHasFormErrors(['mail_smtp_host' => 'required']);

        $this->assertNull($this->settings()->get('mail_driver'));
    }

    public function test_smtp_may_take_the_host_the_server_already_sends_through(): void
    {
        $this->startRequest('smtp');

        $this->page()->fillForm(['mail_driver' => 'smtp', 'mail_smtp_host' => ''])->call('save')->assertHasNoFormErrors();
    }

    public function test_resend_needs_a_key_only_when_the_server_has_none(): void
    {
        $this->page()->fillForm(['mail_driver' => 'resend', 'mail_resend_api_key' => ''])->call('save')->assertHasNoFormErrors();

        $this->startRequest('log', key: null);
        $this->page()->fillForm(['mail_driver' => 'resend', 'mail_resend_api_key' => ''])->call('save')->assertHasFormErrors(['mail_resend_api_key' => 'required']);
    }

    public function test_a_key_written_in_the_panel_wins_over_the_servers(): void
    {
        $this->page()->fillForm(['mail_driver' => 'resend', 'mail_resend_api_key' => 're_panel'])->call('save')->assertHasNoFormErrors();
        $this->startRequest();

        // The one the package of Resend reads first
        $this->assertSame('re_panel', config('resend.api_key'));
    }

    /**
     * The configuration as a new request finds it: the server's, with what the panel saved over it.
     */
    private function startRequest(string $driver = 'resend', ?string $key = 're_server'): void
    {
        config([
            'mail.default' => $driver,
            'mail.from' => ['address' => 'site@example.com', 'name' => 'Server'],
            'mail.mailers.smtp.host' => '127.0.0.1',
            'mail.server' => null,
            'resend.api_key' => $key,
            'services.resend.key' => $key,
        ]);

        (new DynamicMailServiceProvider($this->app))->boot();
    }

    /**
     * @return Testable<MailSettings>
     */
    private function page(): Testable
    {
        return Livewire::test(MailSettings::class);
    }

    private function settings(): SettingsServiceInterface
    {
        return $this->app->make(SettingsServiceInterface::class);
    }
}
