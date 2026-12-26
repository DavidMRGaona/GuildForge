<?php

declare(strict_types=1);

namespace Tests\Feature\AccountDeletion;

use App\Application\AccountDeletion\DTOs\AccountDeactivationDTO;
use App\Application\AccountDeletion\Services\AccountDeactivationInterface;
use App\Application\AccountDeletion\Services\AccountDeletionInterface;
use App\Application\AccountDeletion\Services\AccountRestorationInterface;
use App\Application\Mail\Services\MailTestServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Application\Services\UserServiceInterface;
use App\Domain\AccountDeletion\Enums\AccountDeletionReason;
use App\Domain\Events\UserDeactivated;
use App\Domain\Moderation\Exceptions\InvalidDecisionReasonException;
use App\Infrastructure\Mail\Preferences\CoreMailCategories;
use App\Infrastructure\Persistence\Eloquent\Models\AccountDeactivationReasonModel;
use App\Infrastructure\Persistence\Eloquent\Models\AccountDeletionModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use Tests\Support\Moderation\ReadsDecisionNotices;
use Tests\TestCase;

/** An account the administration deactivates (core#1317): its owner is told why when the administration says so */
final class AccountDeactivationTest extends TestCase
{
    use LazilyRefreshDatabase;
    use ReadsDecisionNotices;

    private const string REASON = 'La cuenta se usa para enviar publicidad o spam.';

    private UserModel $actor;

    private UserModel $person;

    private AccountDeactivationInterface $deactivation;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('es');
        app(SettingsServiceInterface::class)->set('guild_name', 'Asociación de prueba');
        $this->reviewsAt();
        $this->actor = UserModel::factory()->admin()->create(['name' => 'Marta Administradora']);
        $this->person = UserModel::factory()->create();
        $this->deactivation = app(AccountDeactivationInterface::class);
    }

    public function test_the_owner_is_mailed_why_though_the_account_is_already_deactivated(): void
    {
        $result = $this->deactivate(self::REASON);

        $this->assertTrue($result->deactivated);
        $this->assertFalse($result->mailFailed);
        $this->assertTrue($this->person->refresh()->trashed());
        $this->assertCount(1, $this->mailsTo($this->person));
        [$mail] = $this->mailsTo($this->person);
        $this->assertSame('Hemos desactivado tu cuenta en Asociación de prueba', $mail['subject']);
        $this->assertStringContainsString('ya no puedes iniciar sesión', $mail['text']);
        $this->assertStringContainsString('Motivo: '.self::REASON, $mail['text']);
        $this->assertStringContainsString('escribiendo a '.self::REVIEW_ADDRESS, $mail['text']);
        $this->assertStringNotContainsString('Marta', $mail['text']);
        $this->assertStringNotContainsString($this->actor->email, $mail['text']);
        // Nobody could open the bell of an account that cannot sign in
        $this->assertSame([], $this->bellOf($this->person, CoreMailCategories::DECISIONS));
    }

    public function test_without_a_reason_nobody_is_told_and_nothing_is_kept(): void
    {
        Event::fake([UserDeactivated::class]);

        $result = $this->deactivate(null);

        $this->assertTrue($result->deactivated);
        $this->assertFalse($result->mailFailed);
        $this->assertTrue($this->person->refresh()->trashed());
        $this->assertSame([], $this->mailsTo($this->person));
        $this->assertSame(0, AccountDeactivationReasonModel::query()->count());
        Event::assertDispatchedTimes(UserDeactivated::class, 1);
    }

    public function test_a_reason_nobody_could_read_leaves_the_account_active(): void
    {
        try {
            $this->deactivate(" \u{200B}");
            $this->fail('An account was deactivated with a blank reason.');
        } catch (InvalidDecisionReasonException) {
            $this->addToAssertionCount(1);
        }

        $this->assertFalse($this->person->refresh()->trashed());
        $this->assertSame([], $this->mailsTo($this->person));
    }

    public function test_the_reason_does_not_wait_in_the_queue(): void
    {
        $this->holdTheQueue();

        $this->deactivate(self::REASON);

        $this->assertCount(1, $this->waitingNotices());
        $this->assertStringNotContainsString('publicidad', $this->waitingNotices()[0]);
        $this->assertStringNotContainsString($this->person->email, $this->waitingNotices()[0]);
        $this->workTheQueue();
        $this->assertCount(1, $this->mailsTo($this->person));
    }

    public function test_restored_before_the_mail_leaves_nothing_is_said_and_the_reason_is_forgotten(): void
    {
        $this->holdTheQueue();
        $this->deactivate(self::REASON);
        app(AccountRestorationInterface::class)->restore((string) $this->person->id);

        $this->workTheQueue();

        $this->assertSame([], $this->mailsTo($this->person));
        $this->assertSame(0, AccountDeactivationReasonModel::query()->count());
    }

    public function test_deactivated_again_without_telling_the_first_mail_does_not_leave(): void
    {
        $this->holdTheQueue();
        $this->deactivate(self::REASON);
        app(AccountRestorationInterface::class)->restore((string) $this->person->id);
        $this->deactivate(null);

        $this->workTheQueue();

        $this->assertSame([], $this->mailsTo($this->person));
    }

    public function test_anonymized_before_the_mail_leaves_nothing_is_said_and_the_reason_goes(): void
    {
        $this->holdTheQueue();
        $this->deactivate(self::REASON);
        app(UserServiceInterface::class)->anonymize((string) $this->person->id);

        $this->workTheQueue();

        $this->assertSame([], $this->mailsTo($this->person));
        $this->assertSame(0, AccountDeactivationReasonModel::query()->count());
    }

    public function test_whoever_asks_to_leave_only_gets_the_mail_of_leaving(): void
    {
        app(AccountDeletionInterface::class)->request((string) $this->person->id, AccountDeletionReason::OwnRequest);

        $this->assertCount(1, $this->mailsTo($this->person));
        $this->assertStringContainsString('como has pedido', $this->mailsTo($this->person)[0]['text']);
    }

    public function test_an_account_that_left_meanwhile_is_left_alone(): void
    {
        app(AccountDeletionInterface::class)->request((string) $this->person->id, AccountDeletionReason::OwnRequest);

        $result = $this->deactivate(self::REASON);

        $this->assertFalse($result->deactivated);
        $this->assertCount(1, $this->mailsTo($this->person));
        $this->assertSame(0, AccountDeactivationReasonModel::query()->count());
        $this->assertSame(1, AccountDeletionModel::query()->count(), 'Its own request stands.');
    }

    public function test_whoever_deactivates_hears_that_no_mail_will_leave(): void
    {
        app(SettingsServiceInterface::class)->set('mail_enabled', '0');

        $result = $this->deactivate(self::REASON);

        $this->assertTrue($result->deactivated);
        $this->assertTrue($result->mailFailed);
    }

    public function test_a_failure_while_checking_the_mail_neither_shows_an_error_nor_stops_what_follows(): void
    {
        Event::fake([UserDeactivated::class]);
        $this->mock(MailTestServiceInterface::class)->shouldReceive('whyMailWouldNotLeave')->andThrow(new RuntimeException('The settings cannot be read.'));

        $result = app(AccountDeactivationInterface::class)->deactivate((string) $this->actor->id, (string) $this->person->id, self::REASON);

        $this->assertTrue($result->deactivated);
        $this->assertTrue($result->mailFailed);
        $this->assertTrue($this->person->refresh()->trashed());
        Event::assertDispatched(UserDeactivated::class, fn (UserDeactivated $event): bool => $event->userId === (string) $this->person->id);
    }

    private function deactivate(?string $reason): AccountDeactivationDTO
    {
        return $this->deactivation->deactivate((string) $this->actor->id, (string) $this->person->id, $reason);
    }
}
