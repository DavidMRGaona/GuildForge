<?php

declare(strict_types=1);

namespace Tests\Feature\PersonalData\Requests;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Mail\Services\MailTestServiceInterface;
use App\Application\PersonalData\DTOs\PersonalDataAttachmentDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasedDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Application\PersonalData\DTOs\PersonalDataTargetDTO;
use App\Application\PersonalData\Services\PersonalDataReaderInterface;
use App\Application\PersonalData\Services\PersonalDataRequestsInterface;
use App\Application\PersonalData\Services\PersonalDataSourceRegistryInterface;
use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Domain\Events\UserAnonymized;
use App\Domain\PersonalData\Exceptions\PersonalDataRequestRefusedException;
use App\Domain\PersonalData\Requests\PersonalDataErasureProgress;
use App\Domain\PersonalData\Requests\PersonalDataRequestAction;
use App\Domain\PersonalData\Requests\PersonalDataRequestRefusal;
use App\Domain\PersonalData\Requests\PersonalDataRequestRules;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\ArticleModel;
use App\Infrastructure\Persistence\Eloquent\Models\EmailLogModel;
use App\Infrastructure\Persistence\Eloquent\Models\PersonalDataRequestModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\Requests\AddressMark;
use App\Infrastructure\PersonalData\Requests\ErasureReply;
use App\Infrastructure\PersonalData\Requests\PersonalDataRequestLog;
use App\Notifications\PersonalData\PersonalDataCopyMadeNotification;
use ArrayObject;
use Carbon\CarbonImmutable;
use Closure;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Tests\Support\PersonalData\FakeBatchPersonalDataSource;
use Tests\Support\PersonalData\FakePersonalDataSource;
use Tests\Support\PersonalData\PreparesDataExports;
use Tests\Support\Privacy\FakeRetentionPolicy;
use Tests\TestCase;
use ZipArchive;

/**
 * The administration answering a request about somebody's data (core#1059): whose data an address asks
 * for, a copy that leaves nothing behind, and an erasure that does exactly what was shown or nothing.
 */
final class PersonalDataRequestsTest extends TestCase
{
    use LazilyRefreshDatabase;
    use PreparesDataExports;

    private const string ADDRESS = 'lucia.ferrer@example.org';

    /** Told apart by its reference from everything the person reads */
    private const string STAFF_NOTE = 'Ficha ZETA: hay tres contactos con este email.';

    private UserModel $admin;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('es');
        $this->useDataExportsDisk();
        $this->admin = UserModel::factory()->admin()->create();
    }

    // Whose data

    public function test_the_verified_address_of_an_account_asks_for_the_account_and_its_guest_data(): void
    {
        $user = $this->person();

        $target = $this->requests()->targetOfAddress($this->adminId(), ' Lucia.Ferrer@Example.org ');

        $this->assertTrue($target->isAccount());
        $this->assertSame((string) $user->id, $target->subject->userId());
        $this->assertSame(self::ADDRESS, $target->subject->email());
        $this->assertSame([], $target->otherAccounts);
    }

    public function test_a_deactivated_account_is_still_its_owners(): void
    {
        $user = $this->person();
        $user->delete();

        $this->assertSame((string) $user->id, $this->byAddress()->subject->userId());
    }

    public function test_an_address_nobody_proved_is_asked_for_alone_and_the_account_is_pointed_at(): void
    {
        $unverified = $this->person(['email_verified_at' => null]);
        $pending = UserModel::factory()->create(['pending_email' => 'Lucia.Ferrer@example.org']);

        $target = $this->byAddress();

        $this->assertFalse($target->isAccount());
        $this->assertSame(self::ADDRESS, $target->subject->email());
        $this->assertEqualsCanonicalizing([(string) $unverified->id, (string) $pending->id], $target->otherAccounts);
    }

    public function test_an_address_with_no_account_and_an_anonymized_one(): void
    {
        $user = $this->person(['anonymized_at' => now()]);

        $target = $this->byAddress();
        $this->assertFalse($target->isAccount());
        $this->assertSame([], $target->otherAccounts);
        $this->assertRefused(PersonalDataRequestRefusal::UnknownAccount, fn (): mixed => $this->requests()->targetOfAccount($this->adminId(), (string) $user->id));
    }

    public function test_entering_from_the_account_points_at_the_others_that_name_its_address_too(): void
    {
        $user = $this->person();
        $pending = UserModel::factory()->create(['pending_email' => self::ADDRESS]);

        $target = $this->requests()->targetOfAccount($this->adminId(), (string) $user->id);

        $this->assertSame([(string) $pending->id], $target->otherAccounts);
        $this->assertSame($this->byAddress()->otherAccounts, $target->otherAccounts);
        $this->assertSame(PersonalDataErasureProgress::Partial, $this->erase($target)->progress());
    }

    public function test_two_accounts_that_proved_the_same_address_stop_it(): void
    {
        $user = $this->person();
        // As an account from before addresses were stored in lower case
        $other = $this->person(['email' => 'otra@example.org']);
        DB::table('users')->where('id', $other->id)->update(['email' => 'LUCIA.FERRER@example.org']);

        $this->assertRefused(PersonalDataRequestRefusal::AmbiguousAddress, fn (): mixed => $this->byAddress());
        $this->assertRefused(PersonalDataRequestRefusal::AmbiguousAddress, fn (): mixed => $this->requests()->targetOfAccount($this->adminId(), (string) $user->id));
    }

    public function test_an_account_with_an_unverified_address_is_asked_for_by_its_id_alone(): void
    {
        $user = $this->person(['email_verified_at' => null]);

        $target = $this->requests()->targetOfAccount($this->adminId(), (string) $user->id);

        $this->assertSame((string) $user->id, $target->subject->userId());
        $this->assertNull($target->subject->email());
    }

    public function test_what_is_not_an_address_is_refused(): void
    {
        foreach (['', 'lucia', '@', "lucia\0@example.org"] as $text) {
            $this->assertRefused(PersonalDataRequestRefusal::InvalidAddress, fn (): mixed => $this->requests()->targetOfAddress($this->adminId(), $text));
        }
    }

    /** The whole point of telling the two apart, with a source that keeps both kinds of rows */
    public function test_an_account_with_data_of_its_own_and_from_when_it_was_a_guest_gets_both_handed_over_and_erased(): void
    {
        $user = $this->person();
        $rows = [
            ['id' => 'own', 'user_id' => (string) $user->id, 'email' => null],
            ['id' => 'guest', 'user_id' => null, 'email' => 'Lucia.Ferrer@example.org '],
            ['id' => 'other', 'user_id' => null, 'email' => 'otra@example.org'],
        ];
        $matches = static fn (PersonalDataSubject $subject, array $row): bool => ($row['user_id'] !== null && $row['user_id'] === $subject->userId())
            || ($row['user_id'] === null && $subject->matchesEmail($row['email']));
        $this->offerPersonalData(new FakePersonalDataSource('surveys.answers',
            export: static function (PersonalDataSubject $subject) use (&$rows, $matches): PersonalDataExportDTO {
                $mine = array_values(array_filter($rows, static fn (array $row): bool => $matches($subject, $row)));

                return $mine === [] ? PersonalDataExportDTO::nothing() : new PersonalDataExportDTO(
                    ['rows' => array_column($mine, 'id')],
                    array_map(static fn (array $row): PersonalDataRecordDTO => new PersonalDataRecordDTO($row['id'], []), $mine),
                );
            },
            erase: static function (PersonalDataSubject $subject) use (&$rows, $matches): PersonalDataErasureDTO {
                DB::afterCommit(static function () use (&$rows, $matches, $subject): void {
                    $rows = array_values(array_filter($rows, static fn (array $row): bool => ! $matches($subject, $row)));
                });

                return PersonalDataErasureDTO::erased();
            },
        ));

        $target = $this->byAddress();
        $this->assertSame(2, $this->requests()->find($this->adminId(), $target)->sources[0]->records);
        $copy = $this->contentsOf($this->requests()->export($this->adminId(), $target, false)->stream);
        $this->assertSame(['own', 'guest'], json_decode($copy['datos/surveys.answers.json'], true)['data']['rows']);

        $this->erase($target);

        $this->assertSame(['other'], array_column($rows, 'id'));
    }

    /** The same with the core's own sources: the log of mails is found by the address alone */
    public function test_the_cores_own_sources_answer_both_ways(): void
    {
        $this->app->forgetInstance(PersonalDataSourceRegistryInterface::class);
        $this->app->forgetInstance(PersonalDataReaderInterface::class);
        $user = $this->person();
        EmailLogModel::factory()->create(['recipient' => 'Lucia.Ferrer@example.org']);

        $found = $this->foundIn($this->byAddress());
        $this->assertSame(1, $found['core.email-log']);
        $this->assertSame(1, $found['core.account']);

        $user->forceFill(['email_verified_at' => null])->save();
        $found = $this->foundIn($this->byAddress());
        $this->assertSame(1, $found['core.email-log']);
        $this->assertSame(0, $found['core.account'], 'An account that did not prove the address gives nothing.');
    }

    // Who may, and when

    public function test_it_needs_the_permission_on_every_call(): void
    {
        $target = $this->byAddress();
        $editor = (string) UserModel::factory()->editor()->create()->id;

        foreach ($this->everyCall($target, $editor) as $call) {
            $this->assertRefused(PersonalDataRequestRefusal::NotAllowed, $call);
        }
    }

    public function test_nothing_is_done_while_impersonating_not_even_looking(): void
    {
        $target = $this->byAddress();
        $context = Mockery::mock(ImpersonationContextInterface::class);
        $context->shouldReceive('isActive')->andReturn(true);
        $this->app->instance(ImpersonationContextInterface::class, $context);

        foreach ($this->everyCall($target, $this->adminId()) as $call) {
            $this->assertRefused(PersonalDataRequestRefusal::Impersonating, $call);
        }

        $this->assertDatabaseCount('personal_data_requests', 0);
    }

    // Looking

    public function test_it_tells_how_much_there_is_and_never_what(): void
    {
        $this->offerPersonalData(
            new FakePersonalDataSource('forum.posts', fn (): PersonalDataExportDTO => new PersonalDataExportDTO(['a' => 'secreto'], [new PersonalDataRecordDTO('Mensaje secreto', []), new PersonalDataRecordDTO('Otro', [])]), label: 'Mensajes del foro'),
            new FakePersonalDataSource('surveys.answers', label: 'Encuestas'),
            new FakePersonalDataSource('memberships.member', fn (): PersonalDataExportDTO => PersonalDataExportDTO::needsReview('Varias personas usan este email.', new PersonalDataRecordDTO('Ficha', [])), label: 'Socios'),
        );

        $findings = $this->requests()->find($this->adminId(), $this->byAddress());

        $byKey = array_column($findings->sources, null, 'key');
        $this->assertSame(2, $byKey['forum.posts']->records);
        $this->assertSame(0, $byKey['surveys.answers']->records);
        $this->assertSame('Varias personas usan este email.', $byKey['memberships.member']->notice);
        $this->assertStringNotContainsString('secreto', (string) json_encode($findings));
    }

    /** core#1093: counted as it comes, so looking somebody up does not take all they have in memory */
    public function test_what_comes_in_batches_is_counted_whole(): void
    {
        $batch = static fn (int $records): PersonalDataExportDTO => new PersonalDataExportDTO(['messages' => [$records]], array_fill(0, $records, new PersonalDataRecordDTO('Mensaje', [])));
        $this->offerPersonalData(
            new FakeBatchPersonalDataSource('forum.posts', static fn (): array => [$batch(200), $batch(200), $batch(3)]),
            new FakeBatchPersonalDataSource('surveys.answers', static fn (): array => []),
            new FakeBatchPersonalDataSource('inventory.loans', static fn (): array => [$batch(0)]),
            new FakeBatchPersonalDataSource('memberships.member', static fn (): array => [PersonalDataExportDTO::needsReview('Varias personas.', new PersonalDataRecordDTO('Ficha', []), self::STAFF_NOTE)]),
        );

        $sources = array_column($this->requests()->find($this->adminId(), $this->byAddress())->sources, null, 'key');

        $this->assertSame(403, $sources['forum.posts']->records);
        $this->assertSame(0, $sources['surveys.answers']->records);
        $this->assertSame(1, $sources['inventory.loans']->records, 'Something with no record of its own still counts.');
        $this->assertSame(['Varias personas.', self::STAFF_NOTE], [$sources['memberships.member']->notice, $sources['memberships.member']->forStaff]);
    }

    public function test_a_failing_source_stops_looking_copying_and_erasing_and_is_named(): void
    {
        $broken = static fn (): never => throw new RuntimeException('lucia.ferrer@example.org');
        $this->offerPersonalData(new FakePersonalDataSource('forum.posts', $broken, $broken), new FakePersonalDataSource('surveys.answers'));
        $target = $this->byAddress();

        foreach ($this->everyCall($target, $this->adminId(), locate: false) as $call) {
            $refused = $this->assertRefused(PersonalDataRequestRefusal::PersonalDataUnavailable, $call);
            $this->assertSame(['forum.posts'], $refused->failedSources);
            $this->assertStringNotContainsString('lucia', $refused->getMessage());
        }

        $this->assertSame([], $this->filesOnDisk());
        $this->assertDatabaseCount('personal_data_requests', 0);
    }

    // Copies

    public function test_a_copy_is_the_same_zip_and_leaves_no_file_behind(): void
    {
        $copy = $this->requests()->export($this->adminId(), $this->byAddress(), false);

        $this->assertSame([], $this->filesOnDisk(), 'Gone before it is even read.');
        $contents = $this->contentsOf($copy->stream);
        $this->assertArrayHasKey('index.html', $contents);
        $this->assertArrayHasKey('datos/core.account.json', $contents);
        $this->assertNull($copy->told);
        $entry = PersonalDataRequestModel::query()->sole();
        $this->assertSame(PersonalDataRequestAction::Exported, $entry->action);
        $this->assertSame($this->adminId(), $entry->actor_id);
        $this->assertNull($entry->user_id);
        $this->assertSame($this->app->make(AddressMark::class)->of(self::ADDRESS), $entry->address_mark);
    }

    /** core#1155: the panel hands over 20 MB at most, and the rest of the copy is never refused for the files */
    public function test_the_files_that_fit_go_in_and_the_rest_are_counted(): void
    {
        $megabyte = 1024 * 1024;
        /** @var ArrayObject<int, int> $opened */
        $opened = new ArrayObject;
        $file = static fn (string $name, int $bytes): PersonalDataAttachmentDTO => new PersonalDataAttachmentDTO($name, 'video/mp4', $bytes, static function () use ($bytes, $opened): StreamInterface {
            $opened[] = $bytes;

            return Utils::streamFor(str_repeat('a', $bytes));
        });
        $files = [$file('a.mp4', 11 * $megabyte), $file('b.mp4', 11 * $megabyte), $file('c.mp4', 7 * $megabyte), $file('d.mp4', $megabyte)];
        // Random text hardly shrinks: 1.5 MB that nobody knows of until the ZIP is closed
        $text = bin2hex(random_bytes(3 * $megabyte / 2));
        $this->offerPersonalData(new FakePersonalDataSource('surveys.answers', static fn (): PersonalDataExportDTO => new PersonalDataExportDTO(['text' => $text], [new PersonalDataRecordDTO('Respuesta', [], $files)])));
        $target = $this->byAddress();

        $this->requests()->find($this->adminId(), $target);
        $this->assertCount(0, $opened, 'Looking somebody up opens no file.');

        $copy = $this->requests()->export($this->adminId(), $target, false);

        $this->assertLessThanOrEqual(PersonalDataRequestRules::MAX_COPY_BYTES, $copy->bytes);
        $this->assertSame(2, $copy->filesLeftOut);
        $this->assertSame(2, PersonalDataRequestModel::query()->sole()->files_left_out, 'The log says how many.');
        $names = array_keys($this->contentsOf($copy->stream));
        $this->assertContains('archivos/surveys.answers/a.mp4', $names);
        $this->assertContains('archivos/surveys.answers/c.mp4', $names);
        $this->assertNotContains('archivos/surveys.answers/d.mp4', $names);
        $this->assertSame([], $this->filesOnDisk());
    }

    public function test_a_copy_nobody_could_write_down_is_not_handed_over(): void
    {
        $target = $this->byAddress();
        DB::statement('DROP TABLE personal_data_requests');

        try {
            $this->requests()->export($this->adminId(), $target, true);
            $this->fail('Without its entry the copy never leaves.');
        } catch (QueryException) {
            $this->assertSame([], $this->filesOnDisk());
        }
    }

    public function test_the_person_is_told_at_the_address_the_data_is_of(): void
    {
        Notification::fake();
        $this->person();

        $this->assertTrue($this->requests()->export($this->adminId(), $this->byAddress(), true)->told);

        Notification::assertSentOnDemand(PersonalDataCopyMadeNotification::class, function (PersonalDataCopyMadeNotification $notification, array $channels, AnonymousNotifiable $to): bool {
            $text = implode(' ', array_map(strval(...), $notification->toMail($to)->introLines));
            $this->assertStringContainsString('copia de los datos personales', $text);
            $this->assertStringNotContainsString((string) $this->admin->name, $text);

            return $to->routes['mail'] === self::ADDRESS;
        });
    }

    public function test_it_never_says_the_person_was_told_when_no_mail_would_leave(): void
    {
        Notification::fake();
        $mail = Mockery::mock(MailTestServiceInterface::class);
        $mail->shouldReceive('whyMailWouldNotLeave')->andReturn('disabled');
        $this->app->instance(MailTestServiceInterface::class, $mail);

        $this->assertFalse($this->requests()->export($this->adminId(), $this->byAddress(), true)->told);
        Notification::assertNothingSent();
    }

    public function test_an_account_that_did_not_prove_its_address_is_never_written_to(): void
    {
        Notification::fake();
        $user = $this->person(['email_verified_at' => null]);

        $copy = $this->requests()->export($this->adminId(), $this->requests()->targetOfAccount($this->adminId(), (string) $user->id), true);

        $this->assertFalse($copy->told);
        Notification::assertNothingSent();
    }

    public function test_a_copy_that_would_lack_what_is_under_an_unreadable_address_is_refused(): void
    {
        $user = $this->person();
        DB::table('users')->where('id', $user->id)->update(['email' => 'unreadable']);
        $target = $this->requests()->targetOfAccount($this->adminId(), (string) $user->id);

        $this->assertTrue($target->addressUnreadable);
        $this->assertRefused(PersonalDataRequestRefusal::AddressUnreadable, fn (): mixed => $this->requests()->export($this->adminId(), $target, false));
    }

    // Erasing

    public function test_the_preview_changes_nothing_and_says_what_stays(): void
    {
        $user = $this->person();
        $this->offerPersonalData(...$this->sourcesThatKeep());

        $preview = $this->requests()->previewErasure($this->adminId(), $this->byAddress());

        $this->assertSame(['inventory.loans', 'memberships.member', 'transparency.board'], array_map(static fn ($kept): string => $kept->key, $preview->kept));
        $this->assertNull($user->refresh()->deleted_at);
        $this->assertNull($user->anonymized_at);
        $this->assertDatabaseCount('personal_data_requests', 0);
    }

    public function test_erasing_an_address_asks_every_source_and_writes_down_what_stays_without_the_address(): void
    {
        $sources = $this->sourcesThatKeep();
        $this->offerPersonalData(...$sources);

        $done = $this->erase($this->byAddress());

        $this->assertCount(3, $done->kept);
        $entry = PersonalDataRequestModel::query()->sole();
        $this->assertSame(PersonalDataRequestAction::Erased, $entry->action);
        $this->assertSame([
            ['source' => 'inventory.loans', 'until' => null, 'at_least' => false, 'review' => false, 'rest_erased' => false],
            ['source' => 'memberships.member', 'until' => CarbonImmutable::today()->addMonth()->toDateString(), 'at_least' => false, 'review' => true, 'rest_erased' => false],
            ['source' => 'transparency.board', 'until' => CarbonImmutable::today()->addYears(4)->toDateString(), 'at_least' => true, 'review' => false, 'rest_erased' => false],
        ], $entry->kept);
        $this->assertStringNotContainsStringIgnoringCase('lucia', (string) json_encode(DB::table('personal_data_requests')->get()));
    }

    public function test_erasing_an_account_in_use_deactivates_and_anonymizes_it_at_once(): void
    {
        $announced = 0;
        Event::listen(UserAnonymized::class, static function () use (&$announced): void {
            $announced++;
        });
        $user = $this->person();
        $seal = DB::table('users')->where('id', $user->id)->value('session_seal');
        $this->offerCoreSources();

        $this->erase($this->byAddress());

        $user->refresh();
        $this->assertNotNull($user->deleted_at);
        $this->assertNotNull($user->anonymized_at);
        $this->assertNotSame('Lucía Ferrer', $user->name);
        $this->assertNotSame($seal, DB::table('users')->where('id', $user->id)->value('session_seal'), 'Every session ends.');
        $this->assertSame(1, $announced);
        $this->assertSame((string) $user->id, PersonalDataRequestModel::query()->sole()->user_id);
        $this->assertNotNull($this->app->make(PersonalDataRequestLog::class)->about(PersonalDataSubject::forEmail(self::ADDRESS))->first(), 'Whoever knows the address still finds it.');
    }

    public function test_what_changed_since_the_dialog_undoes_everything(): void
    {
        $user = $this->person();
        $until = CarbonImmutable::today()->addYears(2);
        $this->offerPersonalData(new FakePersonalDataSource('memberships.member', erase: static function () use (&$until): PersonalDataErasureDTO {
            return PersonalDataErasureDTO::retainedByLaw($until, 'La ley obliga.');
        }));
        $target = $this->byAddress();
        $acceptance = $this->requests()->previewErasure($this->adminId(), $target)->acceptance();
        $until = CarbonImmutable::today()->addYears(6);

        $this->assertRefused(PersonalDataRequestRefusal::KeptChanged, fn (): mixed => $this->requests()->erase($this->adminId(), $target, $acceptance));

        $this->assertNull($user->refresh()->deleted_at);
        $this->assertNull($user->anonymized_at);
        $this->assertDatabaseCount('personal_data_requests', 0);
    }

    /**
     * Neither the day nor the reason moves: only what the day means, or what whoever answers was told.
     *
     * @return iterable<string, array{PersonalDataErasureDTO, PersonalDataErasureDTO}>
     */
    public static function whatIsReadInTheDialog(): iterable
    {
        $day = CarbonImmutable::parse('2050-03-01');

        yield 'the day is now the earliest one' => [PersonalDataErasureDTO::retainedByLaw($day, 'Motivo.'), PersonalDataErasureDTO::retainedAtLeastUntil($day, 'Motivo.')];
        yield 'the day is no longer the earliest one' => [PersonalDataErasureDTO::retainedAtLeastUntil($day, 'Motivo.'), PersonalDataErasureDTO::retainedByLaw($day, 'Motivo.')];
        yield 'the note for whoever answers' => [PersonalDataErasureDTO::needsReview($day, 'Motivo.', 'Hay dos fichas.'), PersonalDataErasureDTO::needsReview($day, 'Motivo.', 'Hay tres fichas.')];
        yield 'the rest goes too now' => [PersonalDataErasureDTO::needsReview($day, 'Motivo.'), PersonalDataErasureDTO::needsReview($day, 'Motivo.', restErased: true)];
        yield 'the rest stays now' => [PersonalDataErasureDTO::needsReview($day, 'Motivo.', restErased: true), PersonalDataErasureDTO::needsReview($day, 'Motivo.')];
    }

    #[DataProvider('whatIsReadInTheDialog')]
    public function test_everything_the_dialog_says_counts_as_accepted(PersonalDataErasureDTO $shown, PersonalDataErasureDTO $now): void
    {
        $answer = $shown;
        $this->offerPersonalData(new FakePersonalDataSource('transparency.board', erase: static function () use (&$answer): PersonalDataErasureDTO {
            return $answer;
        }));
        $target = $this->byAddress();
        $acceptance = $this->requests()->previewErasure($this->adminId(), $target)->acceptance();
        $answer = $now;

        $this->assertRefused(PersonalDataRequestRefusal::KeptChanged, fn (): mixed => $this->requests()->erase($this->adminId(), $target, $acceptance));
        $this->assertDatabaseCount('personal_data_requests', 0);
    }

    /** With an account and without: something that would go may not be new to whoever confirmed either */
    #[DataProvider('withAndWithoutAccount')]
    public function test_something_new_to_erase_since_the_dialog_undoes_everything(bool $account): void
    {
        $user = $account ? $this->person() : null;
        /** @var int $answers */
        $answers = 0;
        $source = new FakePersonalDataSource('surveys.answers', static function () use (&$answers): PersonalDataExportDTO {
            return $answers === 0 ? PersonalDataExportDTO::nothing() : new PersonalDataExportDTO(['n' => $answers], array_fill(0, $answers, new PersonalDataRecordDTO('Respuesta', [])));
        });
        $this->offerPersonalData($source);
        $target = $this->byAddress();

        foreach ([1, 2] as $later) {
            $preview = $this->requests()->previewErasure($this->adminId(), $target);
            $this->assertCount($answers === 0 ? 0 : 1, $preview->goes());
            $answers = $later;

            $this->assertRefused(PersonalDataRequestRefusal::KeptChanged, fn (): mixed => $this->requests()->erase($this->adminId(), $target, $preview->acceptance()));
        }

        $this->assertNull($user?->refresh()->deleted_at);
        $this->assertDatabaseCount('personal_data_requests', 0);
        $this->erase($target);
        $this->assertDatabaseCount('personal_data_requests', 1);
    }

    /** @return iterable<string, array{bool}> */
    public static function withAndWithoutAccount(): iterable
    {
        yield 'an account' => [true];
        yield 'an address alone' => [false];
    }

    public function test_an_address_somebody_proved_meanwhile_is_not_erased_as_a_guests(): void
    {
        $user = $this->person(['email_verified_at' => null]);
        $source = new FakePersonalDataSource('forum.posts');
        $this->offerPersonalData($source);
        $target = $this->byAddress();
        $acceptance = $this->requests()->previewErasure($this->adminId(), $target)->acceptance();
        $user->forceFill(['email_verified_at' => now()])->save();
        $asked = count($source->erased);

        $this->assertRefused(PersonalDataRequestRefusal::PersonChanged, fn (): mixed => $this->requests()->erase($this->adminId(), $target, $acceptance));
        $this->assertRefused(PersonalDataRequestRefusal::PersonChanged, fn (): mixed => $this->requests()->export($this->adminId(), $target, false));

        $this->assertCount($asked, $source->erased);
    }

    public function test_nobody_erases_themselves_nor_whom_they_may_not_manage(): void
    {
        $this->admin->forceFill(['email' => self::ADDRESS, 'email_verified_at' => now()])->save();
        $target = $this->byAddress();

        $this->assertRefused(PersonalDataRequestRefusal::OwnAccount, fn (): mixed => $this->requests()->previewErasure($this->adminId(), $target));
        $this->assertRefused(PersonalDataRequestRefusal::OwnAccount, fn (): mixed => $this->requests()->erase($this->adminId(), $target, 'x'));
        $this->assertNull($this->admin->refresh()->anonymized_at);
    }

    public function test_the_articles_go_to_the_account_chosen_or_stay_with_the_anonymous_one(): void
    {
        $user = $this->person();
        $heir = UserModel::factory()->create();
        $article = ArticleModel::factory()->create(['author_id' => $user->id]);
        $gone = UserModel::factory()->create();
        $gone->delete();

        foreach ([(string) $gone->id, (string) $user->id] as $nobody) {
            $this->assertRefused(PersonalDataRequestRefusal::TransferRefused, fn (): mixed => $this->erase($this->byAddress(), $nobody));
        }

        $this->erase($this->byAddress(), (string) $heir->id);

        $this->assertSame((string) $heir->id, (string) $article->refresh()->author_id);
    }

    public function test_something_that_fails_after_the_commit_does_not_say_it_was_not_done(): void
    {
        Event::listen(UserAnonymized::class, static fn (): never => throw new RuntimeException('a module fails'));
        $user = $this->person();
        $this->offerCoreSources();

        $done = $this->erase($this->byAddress());

        $this->assertTrue($done->followUpFailed, 'Done, and not in silence.');
        $this->assertNotNull($user->refresh()->anonymized_at);
    }

    /** @return iterable<string, array{array<string, mixed>, bool, string}> */
    public static function whatTheAnswerMustNotHide(): iterable
    {
        yield 'an account by its id alone' => [['email_verified_at' => null], true, 'con tu email sin iniciar sesión'];
        yield 'an address another account names' => [['email_verified_at' => null], false, 'tiene este email sin confirmar'];
        yield 'everything' => [[], false, 'Hemos atendido tu petición'];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    #[DataProvider('whatTheAnswerMustNotHide')]
    public function test_the_answer_for_the_person_says_what_was_not_looked_for(array $attributes, bool $byAccount, string $expected): void
    {
        $user = $this->person($attributes);
        $target = $byAccount ? $this->requests()->targetOfAccount($this->adminId(), (string) $user->id) : $this->byAddress();

        $reply = $this->app->make(ErasureReply::class)->for($this->erase($target));

        $this->assertStringContainsString($expected, $reply);
        $this->assertSame($attributes === [], str_contains($reply, 'atendido'), 'Never answered while something is pending.');
        $this->assertStringNotContainsStringIgnoringCase('lucia', $reply);
    }

    public function test_the_answer_never_says_something_went_when_nobody_touched_anything(): void
    {
        $this->offerPersonalData(new FakePersonalDataSource(
            'contacts.people',
            static fn (): PersonalDataExportDTO => PersonalDataExportDTO::needsReview('Varias personas.', new PersonalDataRecordDTO('Contactos', [])),
            static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::needsReview(CarbonImmutable::today()->addMonth(), 'Varias personas.'),
        ));

        $done = $this->erase($this->byAddress());
        $reply = $this->app->make(ErasureReply::class)->for($done);

        $this->assertSame(PersonalDataErasureProgress::Pending, $done->progress());
        $this->assertStringContainsString('no está terminada', $reply);
        $this->assertStringNotContainsString('atendido', $reply);
        $this->assertStringNotContainsString('borrado', $reply);
    }

    /** core#1381: everything that was surely theirs is gone, and only what could not be told apart waits */
    public function test_the_answer_says_that_the_rest_went_when_only_a_part_waits(): void
    {
        $this->offerPersonalData($this->sourceThatLeavesAPart());

        $done = $this->erase($this->byAddress());
        $reply = $this->app->make(ErasureReply::class)->for($done);

        $this->assertSame(PersonalDataErasureProgress::Partial, $done->progress(), 'Still to be looked into.');
        $this->assertStringContainsString('Hemos borrado una parte de tus datos', $reply);
        $this->assertStringContainsString("Queda por revisar:\n- Contactos: solo una parte, porque no sabemos si es tuya. Lo demás ya está borrado.", $reply);
        $this->assertStringNotContainsString('atendido', $reply);
        $this->assertTrue(PersonalDataRequestModel::query()->sole()->kept[0]['rest_erased'] ?? null);
    }

    /** A source that says so did erase, whatever its export counts */
    public function test_what_went_counts_what_a_source_erased_but_for_a_part(): void
    {
        $this->offerPersonalData(
            $this->sourceThatLeavesAPart(records: 0),
            new FakePersonalDataSource('memberships.member', static fn (): PersonalDataExportDTO => new PersonalDataExportDTO(['a' => 1], [new PersonalDataRecordDTO('Ficha', [])]), static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::needsReview(CarbonImmutable::today()->addMonth(), 'Varias personas.')),
        );

        $preview = $this->requests()->previewErasure($this->adminId(), $this->byAddress());

        $this->assertSame(['contacts.people'], array_column($preview->goes(), 'key'));
    }

    public function test_the_answer_says_at_least_until_when(): void
    {
        $day = CarbonImmutable::today()->addYears(4)->format('d/m/Y');
        $this->offerPersonalData(...$this->sourcesThatKeep());

        $reply = $this->app->make(ErasureReply::class)->for($this->erase($this->byAddress()));

        $this->assertStringContainsString('El cargo sigue vigente. Al menos hasta el '.$day.'.', $reply);
        $this->assertStringNotContainsString('Fecha: '.$day, $reply);
    }

    /** Whoever answers reads it in the panel; neither the copy, the answer, the log nor what is stored has it */
    public function test_the_note_for_whoever_answers_never_leaves_the_panel(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, static function (MessageLogged $message) use (&$logged): void {
            $logged[] = $message->message.json_encode($message->context);
        });
        $this->offerPersonalData(new FakePersonalDataSource(
            'contacts.people',
            static fn (): PersonalDataExportDTO => PersonalDataExportDTO::needsReview('Varias personas.', new PersonalDataRecordDTO('Contactos', ['Aviso' => 'Varias personas.']), self::STAFF_NOTE),
            static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::needsReview(CarbonImmutable::today()->addMonth(), 'Varias personas.', self::STAFF_NOTE),
        ));
        $target = $this->byAddress();

        $finding = $this->requests()->find($this->adminId(), $target)->sources[0];
        $this->assertSame('Varias personas.', $finding->notice);
        $this->assertSame(self::STAFF_NOTE, $finding->forStaff);

        $contents = $this->contentsOf($this->requests()->export($this->adminId(), $target, false)->stream);
        $this->assertStringContainsString('Varias personas.', $contents['index.html']);
        $this->assertStringContainsString('Varias personas.', $contents['datos/contacts.people.json']);
        $reply = $this->app->make(ErasureReply::class)->for($this->erase($target));

        foreach ([...$contents, 'reply' => $reply, 'stored' => (string) json_encode(DB::table('personal_data_requests')->get()), 'log' => implode("\n", $logged)] as $where => $text) {
            $this->assertStringNotContainsString('ZETA', $text, "The note is in {$where}.");
        }
    }

    /**
     * What the log keeps is still data of the person, so the answer says it, the first time too.
     */
    public function test_the_answer_says_what_the_log_keeps_and_until_when(): void
    {
        $this->travelTo('2026-12-24 12:00:00');
        $this->offerCoreSources();
        $account = $this->person();
        $reply = fn (PersonalDataTargetDTO $target): string => $this->app->make(ErasureReply::class)->for($this->erase($target));

        $withAccount = $reply($this->byAddress());
        $this->assertStringContainsString('hasta el 24/12/2029 la fecha, lo que se hizo y una huella cifrada de tu email y el identificador que tenía tu cuenta', $withAccount);

        $this->travelTo('2027-02-01 12:00:00');
        $again = $reply($this->byAddress());
        $this->assertStringContainsString('hasta el 01/02/2030 la fecha, lo que se hizo y una huella cifrada de tu email.', $again);
        $this->assertStringNotContainsString('24/12/2029', $again, 'One day only: the last one.');

        $unverified = $this->person(['email' => 'otra@example.org', 'email_verified_at' => null]);
        $byId = $reply($this->requests()->targetOfAccount($this->adminId(), (string) $unverified->id));
        $this->assertStringContainsString('lo que se hizo y el identificador que tenía tu cuenta', $byId);
        $this->assertStringNotContainsString('huella', $byId);
        $this->assertNotNull($account->refresh()->anonymized_at);
    }

    /** By then everything is erased: the answer may lack the day, never fail */
    public function test_the_answer_goes_without_the_day_when_the_period_cannot_be_read(): void
    {
        $done = $this->erase($this->byAddress());
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults()->failing());

        $this->assertStringContainsString('guardamos la fecha, lo que se hizo y una huella cifrada de tu email.', $this->app->make(ErasureReply::class)->for($done));
    }

    // Logs

    /** Laravel writes the values of a query that fails in its message */
    public function test_a_failing_query_never_takes_the_address_to_the_log(): void
    {
        DB::statement('ALTER TABLE users RENAME COLUMN pending_email TO renamed');

        $refused = $this->assertRefused(PersonalDataRequestRefusal::PersonalDataUnavailable, fn (): mixed => $this->byAddress());

        $this->assertNull($refused->getPrevious());
    }

    public function test_no_log_ever_carries_the_address_nor_the_name(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, static function (MessageLogged $message) use (&$logged): void {
            $logged[] = $message->message.json_encode($message->context);
        });
        $this->person();
        $target = $this->byAddress();
        $this->requests()->find($this->adminId(), $target);
        $this->requests()->export($this->adminId(), $target, true);
        $this->erase($target);

        $ours = implode("\n", $logged);
        $this->assertStringContainsString('looked up', $ours);
        $this->assertStringContainsString('exported', $ours);
        $this->assertStringContainsString('erased', $ours);
        $this->assertStringNotContainsStringIgnoringCase('lucia', $ours);
        $this->assertStringNotContainsStringIgnoringCase('ferrer', $ours);
    }

    /**
     * @return iterable<int, Closure(): mixed>
     */
    private function everyCall(PersonalDataTargetDTO $target, string $actorId, bool $locate = true): iterable
    {
        if ($locate) {
            yield fn (): mixed => $this->requests()->targetOfAddress($actorId, self::ADDRESS);
            yield fn (): mixed => $this->requests()->targetOfAccount($actorId, (string) $this->admin->id);
        }

        yield fn (): mixed => $this->requests()->find($actorId, $target);
        yield fn (): mixed => $this->requests()->previewErasure($actorId, $target);
        yield fn (): mixed => $this->requests()->export($actorId, $target, false);
        yield fn (): mixed => $this->requests()->erase($actorId, $target, 'x');
    }

    private function sourceThatLeavesAPart(int $records = 1): FakePersonalDataSource
    {
        return new FakePersonalDataSource(
            'contacts.people',
            static fn (): PersonalDataExportDTO => $records === 0 ? PersonalDataExportDTO::nothing() : new PersonalDataExportDTO(['a' => 1], [new PersonalDataRecordDTO('Contacto', [])]),
            static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::needsReview(CarbonImmutable::today()->addMonth(), 'Un teléfono está escrito junto a otros.', restErased: true),
            label: 'Contactos',
        );
    }

    /**
     * @return list<FakePersonalDataSource>
     */
    private function sourcesThatKeep(): array
    {
        return [
            new FakePersonalDataSource('forum.posts', erase: static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::anonymized()),
            new FakePersonalDataSource('inventory.loans', erase: static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::retainedIndefinitely('Sin plazo.')),
            new FakePersonalDataSource('memberships.member', erase: static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::needsReview(CarbonImmutable::today()->addMonth(), 'Varias personas.', self::STAFF_NOTE)),
            new FakePersonalDataSource('transparency.board', erase: static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::retainedAtLeastUntil(CarbonImmutable::today()->addYears(4), 'El cargo sigue vigente.')),
        ];
    }

    private function offerCoreSources(): void
    {
        $this->app->forgetInstance(PersonalDataSourceRegistryInterface::class);
        $this->app->forgetInstance(PersonalDataReaderInterface::class);
    }

    private function erase(PersonalDataTargetDTO $target, ?string $transferTo = null): PersonalDataErasedDTO
    {
        $acceptance = $this->requests()->previewErasure($this->adminId(), $target)->acceptance();

        return $this->requests()->erase($this->adminId(), $target, $acceptance, $transferTo);
    }

    /**
     * @return array<string, int>
     */
    private function foundIn(PersonalDataTargetDTO $target): array
    {
        return array_column($this->requests()->find($this->adminId(), $target)->sources, 'records', 'key');
    }

    /**
     * @param  resource  $stream
     * @return array<string, string>
     */
    private function contentsOf($stream): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'copy');
        file_put_contents($path, stream_get_contents($stream));
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $contents = [];

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $contents[(string) $zip->getNameIndex($index)] = (string) $zip->getFromIndex($index);
        }

        $zip->close();
        unlink($path);

        return $contents;
    }

    /**
     * @param  Closure(): mixed  $call
     */
    private function assertRefused(PersonalDataRequestRefusal $reason, Closure $call): PersonalDataRequestRefusedException
    {
        try {
            $call();
        } catch (PersonalDataRequestRefusedException $refused) {
            $this->assertSame($reason, $refused->reason);

            return $refused;
        }

        $this->fail('It should have been refused: '.$reason->value);
    }

    private function byAddress(): PersonalDataTargetDTO
    {
        return $this->requests()->targetOfAddress($this->adminId(), self::ADDRESS);
    }

    private function adminId(): string
    {
        return (string) $this->admin->id;
    }

    private function requests(): PersonalDataRequestsInterface
    {
        return $this->app->make(PersonalDataRequestsInterface::class);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function person(array $attributes = []): UserModel
    {
        return UserModel::factory()->create(['name' => 'Lucía Ferrer', 'display_name' => 'Lucía', 'email' => self::ADDRESS, 'email_verified_at' => now(), ...$attributes]);
    }
}
