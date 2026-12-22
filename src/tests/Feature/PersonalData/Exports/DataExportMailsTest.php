<?php

declare(strict_types=1);

namespace Tests\Feature\PersonalData\Exports;

use App\Infrastructure\Mail\Preferences\CoreMailCategories;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\Exports\DataExportLinks;
use App\Notifications\PersonalData\DataExportFailedNotification;
use App\Notifications\PersonalData\DataExportNotification;
use App\Notifications\PersonalData\DataExportReadyNotification;
use App\Notifications\PersonalData\DataExportRequestedNotification;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The mails about a copy of one's data (core#1058): always sent, never with the data nor the file.
 */
final class DataExportMailsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string ID = '019b4d2a-0000-7000-8000-000000000001';

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('es');
        config(['app.display_timezone' => 'Europe/Madrid']);
    }

    /**
     * @return iterable<string, array{DataExportNotification}>
     */
    public static function mails(): iterable
    {
        yield 'requested' => [new DataExportRequestedNotification('Sitio [x](https://evil.example)', '2027-01-10T10:00:00+00:00')];
        yield 'ready' => [new DataExportReadyNotification('Sitio [x](https://evil.example)', self::ID, '2027-01-17T10:00:00+00:00', [], [])];
        yield 'failed' => [new DataExportFailedNotification('Sitio [x](https://evil.example)')];
    }

    #[DataProvider('mails')]
    public function test_it_is_a_mandatory_security_mail_without_attachments(DataExportNotification $notification): void
    {
        $mail = $notification->toMail(new UserModel);

        $this->assertSame(CoreMailCategories::ACCOUNT_SECURITY, $notification->mailCategory());
        $this->assertSame(['mail'], $notification->via(new UserModel));
        $this->assertContains(ShouldBeEncrypted::class, class_implements($notification));
        $this->assertSame([], $mail->attachments);
        $this->assertSame([], $mail->rawAttachments);
        $this->assertStringNotContainsString('personal_data.', $mail->subject.implode(' ', array_map(strval(...), [...$mail->introLines, $mail->actionText])));
        $this->assertStringNotContainsString('href="https://evil.example"', (string) $mail->render());
        $this->assertStringContainsString('cambia tu contraseña', implode(' ', array_map(strval(...), $mail->introLines)));
    }

    public function test_the_first_one_says_when_it_was_asked_for(): void
    {
        $mail = (new DataExportRequestedNotification('Ejemplo', '2027-01-10T10:00:00+00:00'))->toMail(new UserModel);

        $this->assertSame('Se ha pedido una copia de tus datos en Ejemplo', $mail->subject);
        $this->assertStringContainsString('10/01/2027 11:00', (string) $mail->introLines[0]);
        $this->assertSame(route('profile.show'), $mail->actionUrl);
    }

    public function test_the_ready_one_links_the_signed_address_and_says_until_when(): void
    {
        $mail = (new DataExportReadyNotification('Ejemplo', self::ID, '2027-01-17T10:00:00+00:00', [], []))->toMail(new UserModel);

        $this->assertSame(DataExportLinks::download(self::ID, new CarbonImmutable('2027-01-17T10:00:00+00:00')), $mail->actionUrl);
        $lines = implode(' ', array_map(strval(...), $mail->introLines));
        $this->assertStringContainsString('17/01/2027 11:00', $lines);
        $this->assertStringNotContainsString('desactivadas', $lines);
        $this->assertStringNotContainsString('no indican', $lines);
    }

    public function test_the_ready_one_names_the_modules_left_out(): void
    {
        $mail = (new DataExportReadyNotification('Ejemplo', self::ID, '2027-01-17T10:00:00+00:00', ['game-tables', 'surveys'], []))->toMail(new UserModel);

        $this->assertStringContainsString('desactivadas ahora mismo: game-tables, surveys.', html_entity_decode((string) $mail->render()));
    }

    public function test_the_ready_one_names_the_modules_that_did_not_say_what_they_keep(): void
    {
        $mail = (new DataExportReadyNotification('Ejemplo', self::ID, '2027-01-17T10:00:00+00:00', [], ['tournaments']))->toMail(new UserModel);

        $text = html_entity_decode((string) $mail->render());
        $this->assertStringContainsString('no indican qué datos personales guardan', $text);
        $this->assertStringContainsString('tournaments', $text);
        $this->assertStringNotContainsString('desactivadas', $text);
    }

    public function test_english_has_every_text(): void
    {
        foreach (['requested', 'ready', 'failed'] as $type) {
            foreach (['subject', 'body'] as $part) {
                $key = 'personal_data.exports.mail.'.$type.'.'.$part;
                $this->assertNotSame(__($key, locale: 'es'), __($key, locale: 'en'));
                $this->assertFalse(Str::startsWith((string) __($key, locale: 'en'), 'personal_data.'));
            }
        }
    }
}
