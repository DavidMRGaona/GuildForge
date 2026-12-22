<?php

declare(strict_types=1);

namespace Tests\Feature\Mail\Digest;

use App\Application\Mail\Contracts\MailDeliveryRuleInterface;
use App\Application\Mail\DTOs\MailCategoryDTO;
use App\Application\Mail\DTOs\MailSubjectDTO;
use App\Application\Mail\Services\MailCategoryRegistryInterface;
use App\Application\Mail\Services\MailPauseServiceInterface;
use App\Application\Mail\Services\MailPreferenceServiceInterface;
use App\Application\Mail\Services\MailSubjectMuteServiceInterface;
use App\Application\Mail\Services\MailUnsubscribeLinksInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Mail\Enums\MailDelivery;
use App\Domain\Mail\Enums\MailPauseDuration;
use App\Infrastructure\Mail\Preferences\Rules\CategoryPreferenceRule;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Mail\Message;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Mime\Email;
use Tests\Support\Time\UsesUtcStorage;
use Tests\TestCase;

/**
 * The daily digest (core#333): one mail per person, at the hour set in the panel (display zone),
 * with the notices kept before that hour. Running twice sends nothing twice, and a failure
 * keeps the notices for the next run.
 */
final class SendMailDigestsTest extends TestCase
{
    use LazilyRefreshDatabase;
    use UsesUtcStorage;

    /**
     * @var list<Email>
     */
    private array $sent = [];

    private bool $failing = false;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('es');
        // Stored in UTC, shown in Madrid: in November 08:00 there is 07:00 UTC
        $this->useUtcStorage();
        config(['app.display_timezone' => 'Europe/Madrid']);

        $this->app->make(MailCategoryRegistryInterface::class)->registerMany([
            MailCategoryDTO::optional(
                key: 'example.sign-ups',
                section: 'Ejemplo',
                label: 'Inscripciones en tus mesas',
                description: 'Cuando alguien se apunta',
                digestible: true,
            ),
            MailCategoryDTO::optional(
                key: 'example.changes',
                section: 'Ejemplo',
                label: 'Cambios en tus mesas',
                description: 'Cuando algo cambia',
                digestible: true,
            ),
            // Its mail only goes to whoever turned it on (core#1071)
            MailCategoryDTO::optional(
                key: 'example.documents',
                section: 'Ejemplo',
                label: 'Documentos publicados',
                description: 'Cuando se publica un documento',
                digestible: true,
                mailOffByDefault: true,
            ),
        ], 'example');

        Event::listen(MessageSent::class, function (MessageSent $event): void {
            $this->sent[] = $event->message;
        });
    }

    public function test_at_the_digest_hour_each_person_gets_one_mail_with_their_notices(): void
    {
        $user = UserModel::factory()->create();
        $other = UserModel::factory()->create();
        $this->keep($user, 'example.sign-ups', 'Ana se ha apuntado a «La tumba»', '2026-11-09 18:00:00', 'https://example.test/mesas/1');
        $this->keep($user, 'example.changes', 'La *mesa* cambia de hora', '2026-11-10 06:30:00');
        $this->keep($other, 'example.sign-ups', 'Luis se ha apuntado', '2026-11-10 06:59:00');
        $this->travelTo('2026-11-10 07:05:00');

        $this->artisanCommand('mail:send-digests')->assertSuccessful();

        $this->assertCount(2, $this->sent);
        $mail = $this->mailTo($user);
        $this->assertStringContainsString('2 avisos', (string) $mail->getSubject());
        $html = (string) $mail->getHtmlBody();
        $this->assertStringContainsString('Inscripciones en tus mesas', $html);
        $this->assertStringContainsString('Cambios en tus mesas', $html);
        $this->assertStringContainsString('Ana se ha apuntado a «La tumba»', $html);
        $this->assertStringContainsString('https://example.test/mesas/1', $html);
        // Shown in the display zone, and the text of a module is never Markdown
        $this->assertStringContainsString('09/11 19:00', $html);
        $this->assertStringContainsString('La *mesa* cambia de hora', $html);
        $this->assertSame(0, DB::table('user_mail_digest_items')->count());
    }

    public function test_notices_kept_after_the_hour_wait_for_the_next_day(): void
    {
        $user = UserModel::factory()->create();
        $this->keep($user, 'example.sign-ups', 'Antes de la hora', '2026-11-10 06:59:00');
        $this->keep($user, 'example.sign-ups', 'Después de la hora', '2026-11-10 07:01:00');
        $this->travelTo('2026-11-10 07:05:00');

        $this->artisanCommand('mail:send-digests')->assertSuccessful();

        $this->assertCount(1, $this->sent);
        $this->assertStringNotContainsString('Después de la hora', (string) $this->sent[0]->getHtmlBody());
        $this->assertSame(['Después de la hora'], DB::table('user_mail_digest_items')->pluck('line')->all());
    }

    public function test_before_the_hour_nothing_from_today_is_sent(): void
    {
        $user = UserModel::factory()->create();
        $this->keep($user, 'example.sign-ups', 'De esta madrugada', '2026-11-10 05:00:00');
        $this->travelTo('2026-11-10 06:05:00');

        $this->artisanCommand('mail:send-digests')->assertSuccessful();

        $this->assertCount(0, $this->sent);
        $this->assertSame(1, DB::table('user_mail_digest_items')->count());
    }

    public function test_the_hour_is_the_one_set_in_the_panel_and_follows_summer_time(): void
    {
        $this->app->make(SettingsServiceInterface::class)->set('mail_digest_hour', '20');
        $user = UserModel::factory()->create();
        // 20:00 in Madrid in July is 18:00 UTC
        $this->keep($user, 'example.sign-ups', 'Antes de las ocho', '2026-07-01 17:59:00');
        $this->keep($user, 'example.sign-ups', 'Después de las ocho', '2026-07-01 18:01:00');
        $this->travelTo('2026-07-01 18:05:00');

        $this->artisanCommand('mail:send-digests')->assertSuccessful();

        $this->assertCount(1, $this->sent);
        $this->assertSame(['Después de las ocho'], DB::table('user_mail_digest_items')->pluck('line')->all());
    }

    public function test_running_twice_sends_one_mail(): void
    {
        $user = UserModel::factory()->create();
        $this->keep($user, 'example.sign-ups', 'Ana se ha apuntado', '2026-11-09 18:00:00');
        $this->travelTo('2026-11-10 07:05:00');

        $this->artisanCommand('mail:send-digests')->assertSuccessful();
        $this->travelTo('2026-11-10 08:05:00');
        $this->artisanCommand('mail:send-digests')->assertSuccessful();

        $this->assertCount(1, $this->sent);
    }

    public function test_a_failure_while_sending_keeps_the_notices_for_the_next_run(): void
    {
        $user = UserModel::factory()->create();
        $this->keep($user, 'example.sign-ups', 'Ana se ha apuntado', '2026-11-09 18:00:00');
        $this->travelTo('2026-11-10 07:05:00');
        // The mail fails on its way out, after the notices were read
        $this->failing = true;
        Event::listen(NotificationSending::class, function (): void {
            if ($this->failing) {
                throw new RuntimeException('SMTP down');
            }
        });
        Log::spy();

        $this->artisanCommand('mail:send-digests');

        $this->assertCount(0, $this->sent);
        $this->assertSame(1, DB::table('user_mail_digest_items')->count());

        $this->failing = false;
        $this->travelTo('2026-11-10 08:05:00');
        $this->artisanCommand('mail:send-digests')->assertSuccessful();

        $this->assertCount(1, $this->sentMails());
        $this->assertSame(0, DB::table('user_mail_digest_items')->count());
    }

    public function test_notices_the_person_no_longer_wants_are_dropped_when_the_digest_is_sent(): void
    {
        $user = UserModel::factory()->create();
        $this->keep($user, 'example.sign-ups', 'De una categoría que ya no quiere', '2026-11-09 18:00:00');
        $this->keep($user, 'example.changes', 'De una mesa silenciada', '2026-11-09 18:00:00', subject: new MailSubjectDTO('example.table', 't-1', 'La tumba'));
        $this->keep($user, 'example.changes', 'Sigue queriendo esta', '2026-11-09 19:00:00');
        $this->keep($user, 'example.gone', 'De un módulo desactivado', '2026-11-09 19:00:00');
        $this->app->make(MailPreferenceServiceInterface::class)->update($user, ['example.sign-ups' => MailDelivery::None]);
        $this->app->make(MailSubjectMuteServiceInterface::class)->mute($user, new MailSubjectDTO('example.table', 't-1', 'La tumba'));
        $this->travelTo('2026-11-10 07:05:00');

        $this->artisanCommand('mail:send-digests')->assertSuccessful();

        $this->assertCount(1, $this->sent);
        $html = (string) $this->sent[0]->getHtmlBody();
        $this->assertStringContainsString('Sigue queriendo esta', $html);
        $this->assertStringNotContainsString('ya no quiere', $html);
        $this->assertStringNotContainsString('silenciada', $html);
        $this->assertStringNotContainsString('desactivado', $html);
        $this->assertSame(0, DB::table('user_mail_digest_items')->count());
    }

    public function test_while_paused_the_digest_is_not_sent_and_its_notices_are_dropped(): void
    {
        $user = UserModel::factory()->create();
        $this->keep($user, 'example.sign-ups', 'Ana se ha apuntado', '2026-11-09 18:00:00');
        $this->travelTo('2026-11-10 07:05:00');
        $this->app->make(MailPauseServiceInterface::class)->pause($user, MailPauseDuration::Indefinite);

        $this->artisanCommand('mail:send-digests')->assertSuccessful();

        $this->assertCount(0, $this->sent);
        $this->assertSame(0, DB::table('user_mail_digest_items')->count());
    }

    public function test_switching_back_to_immediate_still_sends_what_was_kept(): void
    {
        $user = UserModel::factory()->create();
        $this->keep($user, 'example.sign-ups', 'Ana se ha apuntado', '2026-11-09 18:00:00');
        $this->app->make(MailPreferenceServiceInterface::class)->update($user, ['example.sign-ups' => MailDelivery::Immediate]);
        $this->travelTo('2026-11-10 07:05:00');

        $this->artisanCommand('mail:send-digests')->assertSuccessful();

        $this->assertCount(1, $this->sent);
    }

    public function test_a_category_off_by_default_goes_in_the_digest_of_whoever_turned_it_on(): void
    {
        $user = UserModel::factory()->create();
        $other = UserModel::factory()->create();
        $this->app->make(MailPreferenceServiceInterface::class)->update($user, ['example.documents' => MailDelivery::Digest]);
        $this->keep($user, 'example.documents', 'Acta publicada', '2026-11-09 18:00:00');
        // Kept by mistake or before the category was off by default: without a choice it is not wanted
        $this->keep($other, 'example.documents', 'Acta publicada', '2026-11-09 18:00:00');
        $this->travelTo('2026-11-10 07:05:00');

        $this->artisanCommand('mail:send-digests')->assertSuccessful();

        $this->assertCount(1, $this->sent);
        $this->assertStringContainsString('Acta publicada', (string) $this->mailTo($user)->getHtmlBody());
        $this->assertSame(0, DB::table('user_mail_digest_items')->count());
    }

    public function test_a_check_that_fails_keeps_the_notices_off_by_default_for_the_next_run(): void
    {
        $user = UserModel::factory()->create();
        $this->app->make(MailPreferenceServiceInterface::class)->update($user, ['example.documents' => MailDelivery::Digest]);
        $this->keep($user, 'example.documents', 'Acta publicada', '2026-11-09 18:00:00');
        $this->keep($user, 'example.sign-ups', 'Ana se ha apuntado', '2026-11-09 18:00:00');
        $this->failingRule();
        $this->failing = true;
        Log::spy();
        $this->travelTo('2026-11-10 07:05:00');

        $this->artisanCommand('mail:send-digests')->assertSuccessful();

        // The usual category goes out, as always; the other one is neither sent nor lost
        $this->assertCount(1, $this->sent);
        $this->assertStringContainsString('Ana se ha apuntado', (string) $this->sent[0]->getHtmlBody());
        $this->assertStringNotContainsString('Acta publicada', (string) $this->sent[0]->getHtmlBody());
        $this->assertSame(['Acta publicada'], DB::table('user_mail_digest_items')->pluck('line')->all());

        $this->failing = false;
        $this->travelTo('2026-11-10 08:05:00');
        $this->artisanCommand('mail:send-digests')->assertSuccessful();

        $sent = $this->sentMails();
        $this->assertCount(2, $sent);
        $this->assertStringContainsString('Acta publicada', (string) $sent[1]->getHtmlBody());
        $this->assertSame(0, DB::table('user_mail_digest_items')->count());
    }

    public function test_a_query_that_fails_in_a_check_never_sends_the_digest_twice(): void
    {
        $user = UserModel::factory()->create();
        $this->keep($user, 'example.sign-ups', 'Ana se ha apuntado', '2026-11-09 18:00:00');
        $this->failingRule(failure: static fn (): mixed => DB::select('select missing_column from users'));
        $this->failing = true;
        Log::spy();

        $this->travelTo('2026-11-10 07:05:00');
        $this->artisanCommand('mail:send-digests');
        $this->travelTo('2026-11-10 08:05:00');
        $this->artisanCommand('mail:send-digests');

        // On PostgreSQL a failed query spoils the whole transaction, the one that deletes the notices included
        $this->assertSame(1, $this->deliveries());
        $this->assertSame(0, DB::table('user_mail_digest_items')->count());
    }

    public function test_a_digest_stopped_by_the_mail_quota_keeps_its_notices(): void
    {
        $settings = $this->app->make(SettingsServiceInterface::class);
        $user = UserModel::factory()->create();
        $this->keep($user, 'example.sign-ups', 'Ana se ha apuntado', '2026-11-09 18:00:00');
        $this->travelTo('2026-11-10 07:05:00');
        $settings->set('mail_quota_daily_limit', '1');
        Mail::raw('Test', static function (Message $message): void {
            $message->to('person@example.com')->subject('Test');
        });
        $this->assertSame(1, $this->deliveries());

        $this->artisanCommand('mail:send-digests')->assertSuccessful();

        $this->assertSame(1, $this->deliveries());
        $this->assertSame(['Ana se ha apuntado'], DB::table('user_mail_digest_items')->pluck('line')->all());

        $settings->set('mail_quota_daily_limit', '0');
        $this->travelTo('2026-11-10 08:05:00');
        $this->artisanCommand('mail:send-digests')->assertSuccessful();

        $this->assertSame(2, $this->deliveries());
        $this->assertSame(0, DB::table('user_mail_digest_items')->count());
    }

    public function test_nothing_is_sent_when_the_notices_cannot_be_deleted(): void
    {
        $user = UserModel::factory()->create();
        $this->keep($user, 'example.sign-ups', 'Ana se ha apuntado', '2026-11-09 18:00:00');
        $this->travelTo('2026-11-10 07:05:00');
        $this->failing = true;
        DB::connection()->beforeExecuting(function (string $query): void {
            if ($this->failing && str_starts_with($query, 'delete from "user_mail_digest_items" where "id" in')) {
                throw new RuntimeException('The notices cannot be deleted');
            }
        });
        Log::spy();

        $this->artisanCommand('mail:send-digests');

        $this->assertSame(0, $this->deliveries());
        $this->assertSame(1, DB::table('user_mail_digest_items')->count());

        $this->failing = false;
        $this->travelTo('2026-11-10 08:05:00');
        $this->artisanCommand('mail:send-digests')->assertSuccessful();

        $this->assertSame(1, $this->deliveries());
        $this->assertSame(0, DB::table('user_mail_digest_items')->count());
    }

    public function test_a_clear_no_drops_the_notice_even_when_another_check_fails(): void
    {
        $user = UserModel::factory()->create();
        $this->app->make(MailPreferenceServiceInterface::class)->update($user, ['example.documents' => MailDelivery::Digest]);
        $this->keep($user, 'example.documents', 'Acta publicada', '2026-11-09 18:00:00');
        $this->failingRule(first: true);
        $this->failing = true;
        Log::spy();
        $this->travelTo('2026-11-10 07:05:00');
        $this->app->make(MailPauseServiceInterface::class)->pause($user, MailPauseDuration::Indefinite);

        $this->artisanCommand('mail:send-digests')->assertSuccessful();

        $this->assertCount(0, $this->sent);
        $this->assertSame(0, DB::table('user_mail_digest_items')->count());
    }

    public function test_an_anonymized_account_gets_nothing_and_its_notices_are_dropped(): void
    {
        $user = UserModel::factory()->create(['anonymized_at' => now()]);
        $this->keep($user, 'example.sign-ups', 'Ana se ha apuntado', '2026-11-09 18:00:00');
        $this->travelTo('2026-11-10 07:05:00');

        $this->artisanCommand('mail:send-digests')->assertSuccessful();

        $this->assertCount(0, $this->sent);
        $this->assertSame(0, DB::table('user_mail_digest_items')->count());
    }

    public function test_a_long_digest_lists_the_newest_notices_and_counts_the_rest(): void
    {
        $user = UserModel::factory()->create();
        for ($i = 0; $i < 105; $i++) {
            $this->keep($user, 'example.sign-ups', sprintf('Aviso número %03d', $i), sprintf('2026-11-09 %02d:%02d:00', 8 + intdiv($i, 60), $i % 60));
        }
        $this->travelTo('2026-11-10 07:05:00');

        $this->artisanCommand('mail:send-digests')->assertSuccessful();

        $html = (string) $this->sent[0]->getHtmlBody();
        $this->assertStringContainsString('105 avisos', (string) $this->sent[0]->getSubject());
        $this->assertStringContainsString('Aviso número 104', $html);
        $this->assertStringNotContainsString('Aviso número 004', $html);
        $this->assertStringContainsString('Y 5 avisos más', $html);
        $this->assertSame(0, DB::table('user_mail_digest_items')->count());
    }

    public function test_notices_older_than_a_week_are_pruned_with_a_warning(): void
    {
        $log = Log::spy();
        $user = UserModel::factory()->create(['anonymized_at' => null]);
        $this->keep($user, 'example.sign-ups', 'Muy antiguo', '2026-11-01 10:00:00');
        $this->travelTo('2026-11-10 06:05:00');

        $this->artisanCommand('mail:send-digests')->assertSuccessful();

        $this->assertSame(0, DB::table('user_mail_digest_items')->count());
        $this->assertCount(0, $this->sent);
        $log->shouldHaveReceived('warning')->once();
    }

    public function test_the_footer_lists_each_category_with_its_unsubscribe_link(): void
    {
        $user = UserModel::factory()->create();
        $links = $this->app->make(MailUnsubscribeLinksInterface::class);
        $this->keep($user, 'example.sign-ups', 'Ana se ha apuntado', '2026-11-09 18:00:00');
        $this->keep($user, 'example.changes', 'La mesa cambia', '2026-11-09 18:00:00');
        $this->travelTo('2026-11-10 07:05:00');

        $this->artisanCommand('mail:send-digests')->assertSuccessful();

        $mail = $this->sent[0];
        $html = (string) $mail->getHtmlBody();
        $text = (string) $mail->getTextBody();
        $this->assertStringContainsString('Recibes este resumen', $html);
        foreach (['example.sign-ups', 'example.changes'] as $key) {
            $this->assertStringContainsString(e($links->unsubscribeUrl($user->id, $key)), $html);
            $this->assertStringContainsString($links->unsubscribeUrl($user->id, $key), $text);
        }
        $this->assertStringContainsString(e($links->preferencesUrl()), $html);
        // Several categories: no header could stop them all at once
        $this->assertFalse($mail->getHeaders()->has('List-Unsubscribe'));
    }

    public function test_a_digest_of_one_category_carries_its_one_click_header(): void
    {
        $user = UserModel::factory()->create();
        $links = $this->app->make(MailUnsubscribeLinksInterface::class);
        $this->keep($user, 'example.sign-ups', 'Ana se ha apuntado', '2026-11-09 18:00:00');
        $this->travelTo('2026-11-10 07:05:00');

        $this->artisanCommand('mail:send-digests')->assertSuccessful();

        $headers = $this->sent[0]->getHeaders();
        $this->assertSame('<'.$links->oneClickUrl($user->id, 'example.sign-ups').'>', $headers->get('List-Unsubscribe')?->getBodyAsString());
        $this->assertSame('List-Unsubscribe=One-Click', $headers->get('List-Unsubscribe-Post')?->getBodyAsString());
    }

    /**
     * One more delivery rule, which throws while `$failing`; with $first it is asked before the core's.
     *
     * @param  (Closure(): mixed)|null  $failure  How it fails; a plain exception by default.
     */
    private function failingRule(bool $first = false, ?Closure $failure = null): void
    {
        $failure ??= static fn (): never => throw new RuntimeException('Unavailable');
        $rule = new readonly class(fn (): bool => $this->failing, $failure) implements MailDeliveryRuleInterface
        {
            /**
             * @param  Closure(): bool  $failing
             * @param  Closure(): mixed  $failure
             */
            public function __construct(private Closure $failing, private Closure $failure) {}

            public function allows(object $user, MailCategoryDTO $category, ?MailSubjectDTO $subject = null): bool
            {
                if (($this->failing)()) {
                    ($this->failure)();
                }

                return true;
            }
        };
        $this->app->instance('test.failing-rule', $rule);

        if ($first) {
            $this->app->instance(CategoryPreferenceRule::class, $rule);

            return;
        }

        $this->app->tag(['test.failing-rule'], MailDeliveryRuleInterface::TAG);
    }

    /**
     * Mails handed to the transport, whatever failed afterwards.
     */
    private function deliveries(): int
    {
        $transport = Mail::mailer()->getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);

        return $transport->messages()->count();
    }

    /**
     * Read again after a run (a property narrowed by an earlier assertion would not be).
     *
     * @return list<Email>
     */
    private function sentMails(): array
    {
        return $this->sent;
    }

    private function keep(UserModel $user, string $category, string $line, string $at, ?string $url = null, ?MailSubjectDTO $subject = null): void
    {
        DB::table('user_mail_digest_items')->insert([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'category' => $category,
            'line' => $line,
            'url' => $url,
            'subject_type' => $subject?->type,
            'subject_id' => $subject?->id,
            'created_at' => $at,
        ]);
    }

    private function mailTo(UserModel $user): Email
    {
        foreach ($this->sent as $mail) {
            if ($mail->getTo()[0]->getAddress() === $user->email) {
                return $mail;
            }
        }

        $this->fail('No digest was sent to '.$user->email);
    }
}
