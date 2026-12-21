<?php

declare(strict_types=1);

namespace Tests\Feature\EventChanges;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\SiteNotifications\Contracts\HasSiteNotification;
use App\Domain\EventChanges\EventSchedule;
use App\Infrastructure\EventChanges\EventMailSubject;
use App\Infrastructure\Mail\Preferences\CoreMailCategories;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Notifications\EventScheduleChangedNotification;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class EventScheduleChangedNotificationTest extends TestCase
{
    use LazilyRefreshDatabase;

    private EventModel $event;

    private UserModel $ana;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2027-01-02 10:00:00');
        config(['app.display_timezone' => 'Europe/Madrid']);
        $this->event = EventModel::factory()->create([
            'title' => 'Partida *de* presentación',
            'slug' => 'partida-de-presentacion',
            'is_published' => true,
            'start_date' => '2027-01-16 17:00:00',
            'end_date' => '2027-01-16 21:00:00',
            'location' => 'Local [nuevo]',
        ]);
        $this->ana = UserModel::factory()->create();
    }

    #[Test]
    public function it_goes_by_mail_and_to_the_bell_in_its_own_category_and_subject(): void
    {
        $notice = $this->notice();

        $this->assertSame(['mail', HasSiteNotification::CHANNEL], $notice->via($this->ana));
        $this->assertSame(CoreMailCategories::EVENT_CHANGES, $notice->mailCategory());

        $subject = $notice->mailSubject();
        $this->assertSame(EventMailSubject::TYPE, $subject->type);
        $this->assertSame($this->event->id, $subject->id);
        $this->assertSame('Partida *de* presentación', $subject->label);
    }

    #[Test]
    public function the_mail_says_what_it_was_and_what_it_is_now_in_the_display_zone(): void
    {
        $mail = $this->notice()->toMail($this->ana);
        $text = implode("\n", array_map(strval(...), $mail->introLines));

        $this->assertStringContainsString('Partida *de* presentación', (string) $mail->subject);
        // 17:00 UTC in January is 18:00 in Madrid; the same day shows its end time alone
        $this->assertStringContainsString('09/01/2027 18:00 – 22:00 → 16/01/2027 18:00 – 22:00', $text);
        // The mail's Markdown: what people wrote is escaped, so it never opens a link
        $this->assertStringContainsString('Local de la asociación → Local \\[nuevo\\]', $text);
        $this->assertSame(url('/eventos/partida-de-presentacion'), $mail->actionUrl);
    }

    #[Test]
    public function what_people_wrote_is_text_in_the_html_part(): void
    {
        $html = (string) $this->notice()->toMail($this->ana)->render();

        $this->assertStringNotContainsString('<em>de</em>', $html);
        $this->assertStringContainsString('Local [nuevo]', $html);
    }

    #[Test]
    public function the_mail_leaves_out_what_did_not_change(): void
    {
        $before = new EventSchedule($this->instant('2027-01-16 17:00:00'), $this->instant('2027-01-16 21:00:00'), null);
        $mail = (new EventScheduleChangedNotification($this->event->id, $before, $this->schedule()))->toMail($this->ana);
        $text = implode("\n", array_map(strval(...), $mail->introLines));

        $this->assertStringNotContainsString('→ 16/01/2027', $text);
        $this->assertStringContainsString('Sin indicar → Local \\[nuevo\\]', $text);
    }

    #[Test]
    public function the_bell_names_the_event_and_groups_its_notices(): void
    {
        $site = $this->notice()->toSiteNotification($this->ana);

        $this->assertStringContainsString('Partida *de* presentación', $site->title);
        $this->assertSame('/eventos/partida-de-presentacion', $site->url);
        $this->assertSame('calendar-days', $site->icon);
        $this->assertSame(EventMailSubject::TYPE.':'.$this->event->id, $site->groupKey);
    }

    #[Test]
    public function it_is_not_delivered_once_the_event_is_gone_unpublished_or_over(): void
    {
        $notice = $this->notice();
        $this->assertTrue($notice->shouldSend($this->ana, 'mail'));

        $this->event->update(['is_published' => false]);
        $this->assertFalse($this->notice()->shouldSend($this->ana, 'mail'));

        $this->event->update(['is_published' => true]);
        Carbon::setTestNow('2027-01-17 10:00:00');
        $this->assertFalse($this->notice()->shouldSend($this->ana, 'mail'));

        Carbon::setTestNow('2027-01-02 10:00:00');
        $this->event->delete();
        $this->assertFalse($this->notice()->shouldSend($this->ana, HasSiteNotification::CHANNEL));
    }

    #[Test]
    public function it_is_not_delivered_while_impersonating(): void
    {
        $context = Mockery::mock(ImpersonationContextInterface::class);
        $context->allows('isActive')->andReturnTrue();
        $this->app->instance(ImpersonationContextInterface::class, $context);

        $this->assertFalse($this->notice()->shouldSend($this->ana, 'mail'));
    }

    private function notice(): EventScheduleChangedNotification
    {
        $before = new EventSchedule($this->instant('2027-01-09 17:00:00'), $this->instant('2027-01-09 21:00:00'), 'Local de la asociación');

        return new EventScheduleChangedNotification($this->event->id, $before, $this->schedule());
    }

    private function schedule(): EventSchedule
    {
        return new EventSchedule($this->instant('2027-01-16 17:00:00'), $this->instant('2027-01-16 21:00:00'), 'Local [nuevo]');
    }

    private function instant(string $utc): DateTimeImmutable
    {
        return new DateTimeImmutable($utc, new DateTimeZone('UTC'));
    }
}
