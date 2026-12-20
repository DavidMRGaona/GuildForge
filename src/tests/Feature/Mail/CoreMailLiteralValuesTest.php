<?php

declare(strict_types=1);

namespace Tests\Feature\Mail;

use App\Application\SystemErrors\DTOs\SystemErrorNoticeDTO;
use App\Domain\Proposals\Enums\ProposalType;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Notifications\InactiveRolesManagerNotification;
use App\Notifications\InactiveRolesNotification;
use App\Notifications\MailDigestNotification;
use App\Notifications\ProposalResolvedNotification;
use App\Notifications\ProposalToReviewNotification;
use App\Notifications\SystemErrors\SystemErrorNotification;
use App\Notifications\SystemErrors\SystemErrorsSummaryNotification;
use App\Notifications\TwoFactor\TwoFactorEnabledNotification;
use App\Notifications\TwoFactorRolesPausedNotification;
use App\Notifications\WelcomeNotification;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\Messages\MailMessage;
use Tests\TestCase;

/**
 * The core's fixed mail lines with values people wrote (core#1014): escaped in the HTML part, as
 * written in the plain text part.
 */
final class CoreMailLiteralValuesTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string VALUE = 'Ana-María *[pulsa](https://evil.test)* sala_1.2';

    public function test_proposal_mails(): void
    {
        $reviewer = UserModel::factory()->create();

        $this->assertLiteral((new ProposalToReviewNotification(ProposalType::Event, 'id', self::VALUE, self::VALUE, 'author', [self::VALUE]))->toMail($reviewer), 3);
        $this->assertLiteral((new ProposalResolvedNotification(ProposalType::Article, 'id', self::VALUE, 'rejected', self::VALUE))->toMail($reviewer), 2);
    }

    public function test_role_mails(): void
    {
        $person = UserModel::factory()->create();

        $this->assertLiteral((new InactiveRolesManagerNotification(self::VALUE, self::VALUE, 'id', ['x']))->toMail($person), 2);
        $this->assertLiteral((new InactiveRolesNotification('Gremio', self::VALUE))->toMail($person));
        $this->assertLiteral((new TwoFactorRolesPausedNotification('Gremio', self::VALUE))->toMail($person));
    }

    public function test_two_factor_security_mail(): void
    {
        $this->assertLiteral((new TwoFactorEnabledNotification(self::VALUE, '2026-12-20T10:00:00+00:00'))->toMail(UserModel::factory()->create()));
    }

    public function test_daily_digest(): void
    {
        $mail = (new MailDigestNotification([[
            'key' => 'core.site-news',
            'label' => self::VALUE,
            'lines' => [
                ['time' => '10:00', 'text' => self::VALUE, 'url' => 'https://example.test/a_b (c)'],
                ['time' => '11:00', 'text' => self::VALUE, 'url' => null],
            ],
        ]], 2))->toMail(UserModel::factory()->create());

        $this->assertLiteral($mail, 3);
        $this->assertStringContainsString('href="https://example.test/a_b%20%28c%29"', (string) $mail->render());
    }

    public function test_system_error_mails(): void
    {
        $error = new SystemErrorNoticeDTO('App\\Jobs\\Send_Mail', 'core', 'app/Jobs/send_mail.php', 12, 3, 5, 'vendor/a_b/c.php', 7);
        $admin = UserModel::factory()->create();

        foreach ([(new SystemErrorNotification($error, false))->toMail($admin), (new SystemErrorsSummaryNotification([$error], 1, 3))->toMail($admin)] as $mail) {
            $text = $this->text($mail);

            $this->assertStringContainsString('Send_Mail', $text);
            $this->assertStringContainsString('app/Jobs/send_mail.php:12', $text);
            $this->assertStringContainsString('vendor/a_b/c.php:7', $text);
            $this->assertStringNotContainsString('\\_', $text);
            $this->assertStringNotContainsString('\\.', $text);
            $this->assertStringContainsString('app/Jobs/send_mail.php', html_entity_decode((string) $mail->render(), ENT_QUOTES | ENT_HTML5));
        }
    }

    public function test_welcome_greeting_escapes_the_name(): void
    {
        $user = UserModel::factory()->create(['name' => self::VALUE]);

        $this->assertLiteral((new WelcomeNotification('Asociación de ejemplo'))->toMail($user));
    }

    public function test_welcome_lines_write_the_site_name_as_text(): void
    {
        $this->assertLiteral((new WelcomeNotification(self::VALUE))->toMail(UserModel::factory()->create(['name' => 'John'])));
    }

    public function test_welcome_mail_without_markdown_in_the_name_is_unchanged_in_both_parts(): void
    {
        $user = UserModel::factory()->create(['name' => 'Jane O\'Brien']);

        $sent = (new WelcomeNotification('Asociación de ejemplo'))->toMail($user);
        $before = (new MailMessage)
            ->subject(__('auth.welcome_subject', ['app' => 'Asociación de ejemplo']))
            ->greeting(__('auth.welcome_greeting', ['name' => 'Jane O\'Brien']))
            ->line(__('auth.welcome_line1', ['app' => 'Asociación de ejemplo']))
            ->line(__('auth.welcome_line2'))
            ->action(__('auth.welcome_action'), route('login'))
            ->line(__('auth.welcome_preferences'))
            ->line(__('auth.welcome_line3', ['app' => 'Asociación de ejemplo']));

        $this->assertSame($before->greeting, $sent->greeting);
        $this->assertSame((string) $before->render(), (string) $sent->render());
        $this->assertSame($this->text($before), $this->text($sent));
    }

    /**
     * The value shows as written in the plain text part ($times times), and in the HTML part as text:
     * no link, no emphasis, no backslash.
     */
    private function assertLiteral(MailMessage $mail, int $times = 1): void
    {
        $text = $this->text($mail);
        $html = (string) $mail->render();

        $this->assertSame($times, substr_count($text, self::VALUE), $text);
        $this->assertStringNotContainsString('\\', $text);
        $this->assertStringNotContainsString('href="https://evil.test', $html);
        $this->assertDoesNotMatchRegularExpression('/<em\b/', $html);
        $this->assertStringNotContainsString('\\', $html);
        $this->assertSame($times, substr_count(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5), self::VALUE));
    }

    private function text(MailMessage $mail): string
    {
        return (string) $this->app->make(Markdown::class)->renderText((string) $mail->markdown, $mail->data());
    }
}
