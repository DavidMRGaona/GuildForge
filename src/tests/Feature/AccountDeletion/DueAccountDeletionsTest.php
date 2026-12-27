<?php

declare(strict_types=1);

namespace Tests\Feature\AccountDeletion;

use App\Application\AccountDeletion\DTOs\AccountDeletionDTO;
use App\Application\AccountDeletion\DTOs\DataToReviewDTO;
use App\Application\AccountDeletion\Services\AccountDeletionInterface;
use App\Application\AccountDeletion\Services\DueAccountDeletionsInterface;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\Services\PersonalDataSourceRegistryInterface;
use App\Domain\AccountDeletion\Enums\AccountDeletionReason;
use App\Domain\Events\UserAnonymized;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Filament\Pages\ModulesPage;
use App\Filament\Pages\PersonalDataPage;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\Sources\AccountPersonalDataSource;
use App\Notifications\AccountDeletion\DeletionsFailedNotification;
use App\Notifications\AccountDeletion\ModulesLeftOutNotification;
use App\Notifications\AccountDeletion\ModulesToBeLeftOutNotification;
use ArrayObject;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Tests\Support\PersonalData\FakePersonalDataSource;
use Tests\Support\PersonalData\OffersPersonalDataSources;
use Tests\TestCase;

/** The daily run over the accounts on their way out (core#1057) */
final class DueAccountDeletionsTest extends TestCase
{
    use LazilyRefreshDatabase;
    use OffersPersonalDataSources;

    private UserModel $admin;

    protected function setUp(): void
    {
        parent::setUp();

        // The migrations first, under the real clock: some stamp the time, which later test classes compare with now
        DB::table('users')->exists();
        Carbon::setTestNow('2026-12-22 10:00:00');
        Notification::fake();
        $this->admin = UserModel::factory()->admin()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_it_anonymizes_only_the_accounts_whose_day_has_come(): void
    {
        $log = Log::spy();
        $due = UserModel::factory()->create(['name' => 'Ana Prueba', 'email' => 'ana@example.org']);
        $this->leave($due);
        Carbon::setTestNow('2026-12-23 10:00:00');
        $waiting = UserModel::factory()->create();
        $this->leave($waiting);
        Carbon::setTestNow('2027-01-05 10:00:00');

        $this->artisanCommand('accounts:complete-deletions')->assertSuccessful();

        $due->refresh();
        $this->assertNotNull($due->anonymized_at);
        $this->assertStringStartsWith('anonymized_', $due->email);
        $this->assertNull($waiting->refresh()->anonymized_at);
        $this->assertDatabaseMissing('account_deletions', ['user_id' => $due->id]);
        $this->assertDatabaseHas('account_deletions', ['user_id' => $waiting->id]);
        $log->shouldHaveReceived('info')->withArgs(static fn (string $message, array $context = []): bool => $message === 'Account deletion completed'
            && $context === ['user_id' => (string) $due->id, 'reason' => 'self', 'inactive_modules' => [], 'undeclared_modules' => [], 'uninstalled_modules' => [], 'to_review' => []])->once();
        Notification::assertNotSentTo($this->admin, DeletionsFailedNotification::class);
    }

    public function test_an_account_already_back_is_left_alone(): void
    {
        $user = UserModel::factory()->create();
        $this->leave($user);
        // Around the model's events, as a script would
        DB::table('users')->where('id', $user->id)->update(['deleted_at' => null]);
        Carbon::setTestNow('2027-01-10');

        $sweep = $this->due()->complete();

        $this->assertSame(0, $sweep->completed);
        $this->assertSame(0, $sweep->failed);
        $this->assertNull($user->refresh()->anonymized_at);
        $this->assertDatabaseMissing('account_deletions', ['user_id' => $user->id]);
    }

    public function test_one_failure_does_not_stop_the_others_and_is_tried_again(): void
    {
        $log = Log::spy();
        $broken = UserModel::factory()->create(['name' => 'Ana Prueba']);
        $fine = UserModel::factory()->create();
        $this->leave($broken);
        $this->leave($fine);
        $down = new ArrayObject([(string) $broken->id => true]);
        $this->offerPersonalData(
            $this->app->make(AccountPersonalDataSource::class),
            new FakePersonalDataSource('forum.posts', erase: static function (PersonalDataSubject $subject) use ($down): PersonalDataErasureDTO {
                if ($down->offsetExists((string) $subject->userId())) {
                    throw new RuntimeException('Ana Prueba is broken');
                }

                return PersonalDataErasureDTO::erased();
            }),
        );
        Carbon::setTestNow('2027-01-06');

        $sweep = $this->due()->complete();

        $this->assertSame(1, $sweep->completed);
        $this->assertSame(1, $sweep->failed);
        $this->assertSame(['forum.posts'], $sweep->failedSources);
        $this->assertNull($broken->refresh()->anonymized_at);
        $this->assertSame('Ana Prueba', $broken->name);
        $this->assertNotNull($fine->refresh()->anonymized_at);
        Notification::assertSentTo($this->admin, DeletionsFailedNotification::class, static fn (DeletionsFailedNotification $notice): bool => $notice->accounts === 1 && $notice->sources === ['forum.posts']);
        $log->shouldHaveReceived('error')->withArgs(static fn (string $message, array $context = []): bool => $message === 'Account deletion failed; it is tried again on the next run'
            && $context === ['user_id' => (string) $broken->id, 'reason' => 'self', 'sources' => ['forum.posts']])->once();

        $down->exchangeArray([]);
        Carbon::setTestNow('2027-01-07');
        $this->assertSame(1, $this->due()->complete()->completed);
        $this->assertNotNull($broken->refresh()->anonymized_at);
    }

    public function test_a_listener_that_fails_afterwards_is_not_a_failed_deletion(): void
    {
        Event::listen(UserAnonymized::class, static fn (): never => throw new RuntimeException('listener down'));
        $user = UserModel::factory()->create();
        $this->leave($user);
        Carbon::setTestNow('2027-01-06');

        $sweep = $this->due()->complete();

        $this->assertSame([1, 0], [$sweep->completed, $sweep->failed]);
        $this->assertNotNull($user->refresh()->anonymized_at);
        Notification::assertNotSentTo($this->admin, DeletionsFailedNotification::class);
    }

    public function test_the_administration_is_reminded_once_of_modules_that_would_keep_their_data(): void
    {
        $this->leave(UserModel::factory()->create());
        $this->leave(UserModel::factory()->create());
        $this->withInactiveModules(['surveys'], ['Tablón antiguo']);
        // Turned off while this process still has it loaded: it is one or the other, never both
        $this->app->make(PersonalDataSourceRegistryInterface::class)->markUndeclared('surveys');
        $this->app->make(PersonalDataSourceRegistryInterface::class)->markUndeclared('inventory');

        Carbon::setTestNow('2027-01-01 10:00:00');
        $this->assertSame(0, $this->due()->remindOfModulesLeftOut(), 'More than three days left.');

        Carbon::setTestNow('2027-01-02 11:00:00');
        $this->artisanCommand('accounts:complete-deletions')->assertSuccessful();
        Notification::assertSentTo($this->admin, ModulesToBeLeftOutNotification::class, static fn (ModulesToBeLeftOutNotification $notice): bool => $notice->accounts === 2
            && $notice->inactiveModules === ['surveys'] && $notice->undeclaredModules === ['inventory'] && $notice->uninstalledModules === ['Tablón antiguo']);

        Carbon::setTestNow('2027-01-03 11:00:00');
        $this->assertSame(0, $this->due()->remindOfModulesLeftOut());
        Notification::assertSentToTimes($this->admin, ModulesToBeLeftOutNotification::class, 1);
    }

    public function test_a_reminder_that_was_not_sent_is_tried_again(): void
    {
        $this->leave(UserModel::factory()->create());
        $this->withInactiveModules(['surveys']);
        Carbon::setTestNow('2027-01-03 11:00:00');
        Notification::shouldReceive('send')->once()->andThrow(new RuntimeException('queue down'));

        $this->assertSame(0, $this->due()->remindOfModulesLeftOut());
        $this->assertDatabaseHas('account_deletions', ['modules_reminded_at' => null]);

        Notification::fake();
        $this->assertSame(1, $this->due()->remindOfModulesLeftOut());
        Notification::assertSentTo($this->admin, ModulesToBeLeftOutNotification::class);
        $this->assertDatabaseMissing('account_deletions', ['modules_reminded_at' => null]);
    }

    public function test_a_module_that_only_does_not_say_what_it_keeps_is_reminded_of_too(): void
    {
        $this->leave(UserModel::factory()->create());
        $this->withInactiveModules([]);
        $this->app->make(PersonalDataSourceRegistryInterface::class)->markUndeclared('inventory');
        Carbon::setTestNow('2027-01-03 11:00:00');

        $this->assertSame(1, $this->due()->remindOfModulesLeftOut());
        Notification::assertSentTo($this->admin, ModulesToBeLeftOutNotification::class, static fn (ModulesToBeLeftOutNotification $notice): bool => $notice->inactiveModules === []
            && $notice->undeclaredModules === ['inventory']);
    }

    public function test_nobody_is_reminded_when_every_module_runs(): void
    {
        $this->leave(UserModel::factory()->create());
        $this->withInactiveModules([]);
        Carbon::setTestNow('2027-01-04');

        $this->assertSame(0, $this->due()->remindOfModulesLeftOut());
        $this->assertDatabaseHas('account_deletions', ['modules_reminded_at' => null]);
    }

    public function test_what_inactive_modules_kept_is_told_afterwards(): void
    {
        $user = UserModel::factory()->create();
        $this->leave($user);
        $this->app->make(PersonalDataSourceRegistryInterface::class)->markUndeclared('inventory');
        $this->withInactiveModules(['surveys'], ['Tablón antiguo']);
        Carbon::setTestNow('2027-01-06');

        $sweep = $this->due()->complete();

        $this->assertSame(1, $sweep->completed, 'Warned, never blocked.');
        $this->assertSame(['surveys'], $sweep->modulesLeftOut->inactive);
        $this->assertSame(['inventory'], $sweep->modulesLeftOut->undeclared);
        $this->assertSame(['Tablón antiguo'], $sweep->modulesLeftOut->uninstalled);
        Notification::assertSentTo($this->admin, ModulesLeftOutNotification::class, static fn (ModulesLeftOutNotification $notice): bool => $notice->accounts === 1
            && $notice->inactiveModules === ['surveys'] && $notice->undeclaredModules === ['inventory'] && $notice->uninstalledModules === ['Tablón antiguo']);
    }

    public function test_a_notice_that_cannot_be_repeated_leaves_a_record_when_it_was_not_sent(): void
    {
        $user = UserModel::factory()->create();
        $this->leave($user);
        $this->withInactiveModules(['surveys']);
        Carbon::setTestNow('2027-01-06');
        $log = Log::spy();
        Notification::shouldReceive('send')->andThrow(new RuntimeException('queue down'));

        $this->assertSame(1, $this->due()->complete()->completed);

        $log->shouldHaveReceived('error')->withArgs(static fn (string $message, array $context = []): bool => str_contains($message, 'nobody was told')
            && $context === ['accounts' => 1, 'inactive_modules' => ['surveys'], 'undeclared_modules' => [], 'uninstalled_modules' => [], 'to_review' => []])->once();
    }

    /** Both who asked for it and who left for lack of use end here (core#1272) */
    public function test_what_somebody_has_to_review_is_told_in_one_notice_with_numbers_only(): void
    {
        app()->setLocale('es');
        $log = Log::spy();
        $ana = UserModel::factory()->create(['name' => 'Ana Prueba', 'email' => 'ana@example.org']);
        $this->leave($ana);
        $this->leave(UserModel::factory()->create());
        $this->leave(UserModel::factory()->create());
        $review = static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::needsReview(Carbon::now()->addMonth(), 'Hay dos fichas con el email de Ana Prueba');
        $this->offerPersonalData(
            $this->app->make(AccountPersonalDataSource::class),
            new FakePersonalDataSource('contacts.people', erase: $review, label: 'Personas de contacto'),
            new FakePersonalDataSource('memberships.members', erase: static fn (PersonalDataSubject $subject): PersonalDataErasureDTO => $subject->userId() === (string) $ana->id
                ? $review()
                // Kept, but nobody has to look into it
                : PersonalDataErasureDTO::retainedByLaw(Carbon::now()->addYear(), 'Por ley'), label: 'Fichas de socio'),
        );
        $this->withInactiveModules([]);
        Carbon::setTestNow('2027-01-06');

        $sweep = $this->due()->complete();

        $this->assertSame(3, $sweep->completed);
        Notification::assertSentToTimes($this->admin, ModulesLeftOutNotification::class, 1);
        $notice = Notification::sent($this->admin, ModulesLeftOutNotification::class)->sole();
        $this->assertSame(3, $notice->accounts);
        $told = implode(' ', array_map(strval(...), $notice->toMail($this->admin)->introLines));
        $this->assertStringContainsString('Personas de contacto (3 cuentas), Fichas de socio (1 cuenta)', $told);
        $this->assertStringContainsString('Personas de contacto (3 cuentas), Fichas de socio (1 cuenta)', $notice->toSiteNotification($this->admin)->body);
        $this->assertStringContainsString('en el módulo de cada apartado', $told);
        // Neither whose they were, nor what each module says of it, nor modules there are none of
        foreach (['Ana', 'dos fichas', 'Por ley', (string) $ana->id, 'no funcionan'] as $never) {
            $this->assertStringNotContainsString($never, $told);
        }
        $this->assertSame(PersonalDataPage::getUrl(), $notice->toMail($this->admin)->actionUrl);
        $log->shouldHaveReceived('info')->withArgs(static fn (string $message, array $context = []): bool => $message === 'Account deletion completed'
            && $context['user_id'] === (string) $ana->id && $context['to_review'] === ['contacts.people', 'memberships.members'])->once();
    }

    /** core#1381: the same source may leave one account untouched and another with only a part to review */
    public function test_what_was_erased_but_for_a_part_is_told_apart_from_what_nobody_touched(): void
    {
        app()->setLocale('es');
        $ana = UserModel::factory()->create();
        $this->leave($ana);
        $this->leave(UserModel::factory()->create());
        $this->leave(UserModel::factory()->create());
        $this->offerPersonalData(
            $this->app->make(AccountPersonalDataSource::class),
            new FakePersonalDataSource('contacts.people', erase: static fn (PersonalDataSubject $subject): PersonalDataErasureDTO => PersonalDataErasureDTO::needsReview(
                Carbon::now()->addMonth(),
                'No se sabe de quién es',
                restErased: $subject->userId() !== (string) $ana->id,
            ), label: 'Personas de contacto'),
        );
        $this->withInactiveModules([]);
        Carbon::setTestNow('2027-01-06');

        $this->due()->complete();

        $notice = Notification::sent($this->admin, ModulesLeftOutNotification::class)->sole();
        $mail = $notice->toMail($this->admin);
        $told = implode(' ', array_map(strval(...), $mail->introLines));

        foreach ([$told, (string) $notice->toSiteNotification($this->admin)->body] as $text) {
            $this->assertStringContainsString('Aquí hay datos que nadie ha tocado, porque no se puede saber de quién son: Personas de contacto (1 cuenta).', $text);
            $this->assertStringContainsString('Aquí se ha borrado todo menos una parte que hay que revisar: Personas de contacto (2 cuentas).', $text);
        }
        $this->assertStringContainsString('Suelen ser fichas con un email repetido', $told);
        $this->assertStringContainsString('como un teléfono en una lista', $told);
        $this->assertSame(PersonalDataPage::getUrl(), $mail->actionUrl);
    }

    public function test_only_a_part_to_review_is_never_told_as_untouched(): void
    {
        app()->setLocale('es');
        $this->leave(UserModel::factory()->create());
        $this->offerToReview(restErased: true);
        $this->withInactiveModules([]);
        Carbon::setTestNow('2027-01-06');

        $this->due()->complete();

        $told = implode(' ', array_map(strval(...), Notification::sent($this->admin, ModulesLeftOutNotification::class)->sole()->toMail($this->admin)->introLines));
        $this->assertStringNotContainsString('nadie ha tocado', $told);
        $this->assertStringNotContainsString('email repetido', $told);
    }

    /** One that leaves data in both ways is one account, and turning modules on comes first */
    public function test_an_account_with_modules_left_out_and_something_to_review_counts_once(): void
    {
        $this->leave(UserModel::factory()->create());
        $this->offerToReview();
        $this->withInactiveModules(['surveys']);
        Carbon::setTestNow('2027-01-06');

        $this->due()->complete();

        Notification::assertSentToTimes($this->admin, ModulesLeftOutNotification::class, 1);
        $notice = Notification::sent($this->admin, ModulesLeftOutNotification::class)->sole();
        $this->assertSame([1, ['surveys']], [$notice->accounts, $notice->inactiveModules]);
        $this->assertCount(1, $notice->toReview);
        $this->assertSame(ModulesPage::getUrl(), $notice->toMail($this->admin)->actionUrl);
    }

    public function test_what_is_to_review_leaves_a_record_when_nobody_was_told(): void
    {
        $this->leave(UserModel::factory()->create());
        $this->leave(UserModel::factory()->create());
        $this->offerToReview();
        $this->withInactiveModules([]);
        Carbon::setTestNow('2027-01-06');
        $log = Log::spy();
        Notification::shouldReceive('send')->andThrow(new RuntimeException('queue down'));

        $this->assertSame(2, $this->due()->complete()->completed);

        $log->shouldHaveReceived('error')->withArgs(static fn (string $message, array $context = []): bool => str_contains($message, 'nobody was told')
            && $context === ['accounts' => 2, 'inactive_modules' => [], 'undeclared_modules' => [], 'uninstalled_modules' => [], 'to_review' => ['contacts.people' => 2]])->once();
    }

    /** core#1381: one source may leave some accounts untouched and others but for a part, all of them to look into */
    public function test_the_record_adds_up_both_kinds_of_review_of_a_source(): void
    {
        $ana = UserModel::factory()->create();
        $this->leave($ana);
        $this->leave(UserModel::factory()->create());
        $this->leave(UserModel::factory()->create());
        $this->offerPersonalData(
            $this->app->make(AccountPersonalDataSource::class),
            new FakePersonalDataSource('contacts.people', erase: static fn (PersonalDataSubject $subject): PersonalDataErasureDTO => PersonalDataErasureDTO::needsReview(
                Carbon::now()->addMonth(),
                'No se sabe de quién es',
                restErased: $subject->userId() !== (string) $ana->id,
            ), label: 'Personas de contacto'),
        );
        $this->withInactiveModules([]);
        Carbon::setTestNow('2027-01-06');
        $log = Log::spy();
        Notification::shouldReceive('send')->andThrow(new RuntimeException('queue down'));

        $this->assertSame(3, $this->due()->complete()->completed);

        $log->shouldHaveReceived('error')->withArgs(static fn (string $message, array $context = []): bool => str_contains($message, 'nobody was told')
            && $context['to_review'] === ['contacts.people' => 3])->once();
    }

    /** Queued by the version before core#1272, and sent by this one */
    public function test_a_notice_queued_before_there_was_anything_to_review_is_still_sent(): void
    {
        // As that version wrote it
        $notice = unserialize('O:60:"'.ModulesLeftOutNotification::class.'":4:{s:8:"accounts";i:1;s:15:"inactiveModules";a:1:{i:0;s:7:"surveys";}s:17:"undeclaredModules";a:0:{}s:18:"uninstalledModules";a:0:{}}');

        $this->assertInstanceOf(ModulesLeftOutNotification::class, $notice);
        $this->assertStringContainsString('surveys', implode(' ', array_map(strval(...), $notice->toMail($this->admin)->introLines)));
        $this->assertStringContainsString('surveys', (string) $notice->toSiteNotification($this->admin)->body);
        $this->assertSame(ModulesPage::getUrl(), $notice->toMail($this->admin)->actionUrl);
    }

    public function test_what_is_to_review_survives_the_queue(): void
    {
        $notice = (new ModulesLeftOutNotification(2, [], [], []))->reviewing([(new DataToReviewDTO('contacts.people', 'Personas de contacto', 2))->withRestErased(true)]);

        $this->assertTrue($notice->toReview[0]->restErased);
        $this->assertEquals($notice->toReview, unserialize(serialize($notice))->toReview);
    }

    /** Queued by the version before core#1381, and sent by this one */
    public function test_a_notice_queued_before_there_were_two_kinds_of_review_is_told_as_before(): void
    {
        app()->setLocale('es');
        // As that version wrote it
        $kept = unserialize('O:52:"'.DataToReviewDTO::class.'":3:{s:6:"source";s:15:"contacts.people";s:5:"label";s:20:"Personas de contacto";s:8:"accounts";i:2;}');
        $this->assertInstanceOf(DataToReviewDTO::class, $kept);

        $notice = (new ModulesLeftOutNotification(2, [], [], []))->reviewing([$kept]);

        $this->assertStringContainsString('nadie ha tocado, porque no se puede saber de quién son: Personas de contacto (2 cuentas)', implode(' ', array_map(strval(...), $notice->toMail($this->admin)->introLines)));
    }

    public function test_with_nothing_left_nobody_is_told(): void
    {
        $this->leave(UserModel::factory()->create());
        $this->offerPersonalData(
            $this->app->make(AccountPersonalDataSource::class),
            new FakePersonalDataSource('memberships.members', erase: static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::retainedByLaw(Carbon::now()->addYear(), 'Por ley')),
        );
        $this->withInactiveModules([]);
        Carbon::setTestNow('2027-01-06');

        $this->assertSame(1, $this->due()->complete()->completed);

        Notification::assertNotSentTo($this->admin, ModulesLeftOutNotification::class);
    }

    private function offerToReview(bool $restErased = false): void
    {
        $this->offerPersonalData(
            $this->app->make(AccountPersonalDataSource::class),
            new FakePersonalDataSource('contacts.people', erase: static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::needsReview(Carbon::now()->addMonth(), 'No se sabe de quién es', restErased: $restErased), label: 'Personas de contacto'),
        );
    }

    private function leave(UserModel $user): AccountDeletionDTO
    {
        return $this->app->make(AccountDeletionInterface::class)->request((string) $user->id, AccountDeletionReason::OwnRequest)->deletion;
    }

    private function due(): DueAccountDeletionsInterface
    {
        return $this->app->make(DueAccountDeletionsInterface::class);
    }
}
