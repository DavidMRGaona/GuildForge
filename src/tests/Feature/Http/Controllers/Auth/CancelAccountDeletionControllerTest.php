<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Controllers\Auth;

use App\Application\AccountDeletion\Services\AccountDeletionInterface;
use App\Application\Impersonation\Services\ImpersonationServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\AccountDeletion\Enums\AccountDeletionReason;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Infrastructure\Persistence\Eloquent\Models\AccountDeletionModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Notifications\AccountDeletion\AccountDeletionRequestedNotification;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/**
 * The link of the mail (core#1057), followed as a person would: from the mail itself, sent through a
 * real queue to an account already deactivated.
 */
final class CancelAccountDeletionControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('es');
        // The migrations first, under the real clock: some stamp the time, which later test classes compare with now
        DB::table('users')->exists();
        Carbon::setTestNow('2026-12-22 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_the_mail_reaches_a_deactivated_account_and_its_link_brings_it_back(): void
    {
        config(['queue.default' => 'database']);
        $user = UserModel::factory()->create(['email' => 'ana@example.org']);
        $this->leave($user);

        // What waits in the queue names nobody
        $payloads = DB::table('jobs')->pluck('payload')->implode(' ');
        $this->assertStringContainsString('AccountDeletionRequestedNotification', $payloads);
        $this->assertStringNotContainsString('ana@example.org', $payloads);
        $this->workTheQueue();

        $transport = Mail::mailer('array')->getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);
        $this->assertCount(1, $transport->messages());
        $message = $transport->messages()->sole()->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $message);
        $this->assertSame('ana@example.org', $message->getTo()[0]->getAddress());
        $this->assertStringContainsString('05/01/2027', (string) $message->getTextBody());
        $this->assertSame(1, preg_match('#https?://[^\s"]*/cuenta/baja/[^\s")]+#', html_entity_decode((string) $message->getTextBody()), $found));

        // Opening it, as a mail reader may, changes nothing
        $this->get($found[0])->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Auth/CancelAccountDeletion')
            ->whereNot('dueAt', null)
            ->has('actionUrl'));
        $this->assertSoftDeleted($user);

        $this->post($found[0])->assertRedirect($found[0]);
        $this->assertNotSoftDeleted($user);
        $this->assertGuest();
        $this->get($found[0])->assertOk()->assertInertia(fn (Assert $page) => $page->where('cancelled', true)->where('actionUrl', null));

        // Once
        $this->post($found[0])->assertRedirect($found[0]);
        $this->get($found[0])->assertStatus(410)->assertInertia(fn (Assert $page) => $page->where('cancelled', false)->where('dueAt', null)->where('actionUrl', null));
    }

    public function test_a_mail_still_waiting_is_not_sent_once_cancelled(): void
    {
        config(['queue.default' => 'database']);
        $id = $this->leave(UserModel::factory()->create());
        $this->post($this->link($id));

        $this->workTheQueue();

        $transport = Mail::mailer('array')->getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);
        $this->assertCount(0, $transport->messages());
    }

    public function test_the_page_is_private(): void
    {
        $response = $this->get($this->link($this->leave(UserModel::factory()->create())));

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('noindex', (string) $response->headers->get('X-Robots-Tag'));
    }

    public function test_a_link_that_was_changed_or_expired_does_nothing(): void
    {
        $user = UserModel::factory()->create();
        $id = $this->leave($user);
        $other = $this->leave(UserModel::factory()->create());
        $link = $this->link($id);

        foreach ([
            route('account-deletion.cancel', ['deletion' => $id]),
            str_replace($other, $id, $this->link($other)),
            str_replace('expires=', 'expires=9', $link),
        ] as $forged) {
            $this->get($forged)->assertStatus(410);
            $this->post($forged)->assertRedirect();
        }
        $this->assertSoftDeleted($user);

        Carbon::setTestNow('2027-01-05 10:00:01');
        $this->get($link)->assertStatus(410);
        $this->post($link)->assertRedirect();
        $this->assertSoftDeleted($user);
        $this->assertDatabaseHas('account_deletions', ['id' => $id]);
    }

    public function test_it_acts_on_the_account_of_the_link_whoever_is_signed_in(): void
    {
        $user = UserModel::factory()->create();
        $link = $this->link($this->leave($user));
        $somebody = UserModel::factory()->create();

        $this->actingAs($somebody)->post($link)->assertRedirect($link);

        $this->assertNotSoftDeleted($user);
        $this->assertAuthenticatedAs($somebody);
    }

    #[DataProvider('modes')]
    public function test_it_changes_nothing_while_impersonating(ImpersonationMode $mode): void
    {
        $user = UserModel::factory()->create();
        $link = $this->link($this->leave($user));
        $admin = UserModel::factory()->admin()->create();
        $this->actingAs($admin);
        $this->app->make(ImpersonationServiceInterface::class)->start($admin->refresh(), UserModel::factory()->create(), $mode);

        $this->post($link);

        $this->assertSoftDeleted($user);
        $this->assertDatabaseHas('account_deletions', ['user_id' => $user->id]);
    }

    /**
     * @return iterable<string, array{ImpersonationMode}>
     */
    public static function modes(): iterable
    {
        yield 'read only' => [ImpersonationMode::ReadOnly];
        yield 'simulate' => [ImpersonationMode::Simulate];
    }

    public function test_it_works_during_maintenance(): void
    {
        $user = UserModel::factory()->create();
        $link = $this->link($this->leave($user));
        $this->app->make(SettingsServiceInterface::class)->set('maintenance_enabled', '1');

        $this->get($link)->assertOk();
        $this->post($link)->assertRedirect();
        $this->assertNotSoftDeleted($user);
    }

    private function workTheQueue(): void
    {
        // The worker stops above its memory limit, which a long run of the suite may already use
        $this->artisanCommand('queue:work', ['--stop-when-empty' => true, '--memory' => 4096])->assertSuccessful()->run();
    }

    private function leave(UserModel $user): string
    {
        return $this->app->make(AccountDeletionInterface::class)->request((string) $user->id, AccountDeletionReason::OwnRequest)->deletion->id;
    }

    private function link(string $deletionId): string
    {
        return URL::temporarySignedRoute(
            AccountDeletionRequestedNotification::CANCEL_ROUTE,
            AccountDeletionModel::query()->findOrFail($deletionId)->due_at,
            ['deletion' => $deletionId],
        );
    }
}
