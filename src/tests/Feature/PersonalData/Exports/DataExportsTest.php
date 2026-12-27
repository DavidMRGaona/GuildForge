<?php

declare(strict_types=1);

namespace Tests\Feature\PersonalData\Exports;

use App\Application\PersonalData\DTOs\PersonalDataAttachmentDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Application\PersonalData\Services\DataExportsInterface;
use App\Application\PersonalData\Services\PersonalDataArchiveBuilderInterface;
use App\Application\PersonalData\Services\PersonalDataSourceRegistryInterface;
use App\Application\Services\AuthServiceInterface;
use App\Application\Services\UserServiceInterface;
use App\Domain\PersonalData\Exceptions\DataExportRefusedException;
use App\Domain\PersonalData\Exceptions\PersonalDataArchiveException;
use App\Domain\PersonalData\Exports\DataExportRefusal;
use App\Domain\PersonalData\Exports\DataExportRules;
use App\Domain\PersonalData\Exports\DataExportStatus;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Infrastructure\Persistence\Eloquent\Models\PersonalDataExportModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\Exports\AccountPasswordMark;
use App\Infrastructure\PersonalData\Exports\BuildDataExportJob;
use App\Infrastructure\PersonalData\Exports\DataExportFiles;
use App\Infrastructure\PersonalData\Exports\DataExportNotices;
use App\Infrastructure\PersonalData\Exports\DataExports;
use App\Infrastructure\PersonalData\SourceReadingWatch;
use App\Notifications\PersonalData\DataExportFailedNotification;
use App\Notifications\PersonalData\DataExportReadyNotification;
use App\Notifications\PersonalData\DataExportRequestedNotification;
use ArrayObject;
use Closure;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Tests\Support\PersonalData\FakePersonalDataSource;
use Tests\Support\PersonalData\PreparesDataExports;
use Tests\TestCase;
use Throwable;
use ZipArchive;

/**
 * Asking for a copy of one's data, preparing it, keeping it and letting it go (core#1058).
 */
final class DataExportsTest extends TestCase
{
    use LazilyRefreshDatabase;
    use PreparesDataExports;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->useDataExportsDisk();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_asking_prepares_the_copy_and_mails_twice(): void
    {
        $user = UserModel::factory()->create();

        $export = $this->readyExport($user);

        $this->assertSame(DataExportStatus::Ready, $export->status);
        $this->assertSame([$export->file], $this->filesOnDisk());
        $this->assertNotNull($export->ready_at);
        $this->assertSame($export->ready_at->copy()->addDays(7)->getTimestamp(), $export->expires_at?->getTimestamp());
        Notification::assertSentToTimes($user, DataExportRequestedNotification::class, 1);
        Notification::assertSentToTimes($user, DataExportReadyNotification::class, 1);
    }

    public function test_the_file_says_nothing_of_the_person_and_only_its_owner_reads_it(): void
    {
        $user = UserModel::factory()->create();

        $file = (string) $this->readyExport($user)->file;

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{40}\.zip$/', $file);
        $path = Storage::disk(DataExportFiles::DISK)->path($file);
        $this->assertSame('0600', substr(sprintf('%o', fileperms($path)), -4));
    }

    public function test_the_cleaning_closes_again_files_something_opened(): void
    {
        $file = (string) $this->readyExport(UserModel::factory()->create())->file;
        $disk = Storage::disk(DataExportFiles::DISK);
        // As a start of the server that opens the whole storage folder does
        chmod($disk->path($file), 0775);
        chmod($disk->path(''), 0775);

        $this->dataExports()->prune();
        clearstatcache();

        $this->assertSame(0600, fileperms($disk->path($file)) & 0777);
        $this->assertSame(0700, fileperms($disk->path('')) & 0777);
    }

    public function test_the_disk_is_private_and_out_of_public(): void
    {
        $disk = config('filesystems.disks.'.DataExportFiles::DISK);

        $this->assertSame('local', $disk['driver']);
        $this->assertFalse($disk['serve']);
        $this->assertSame('private', $disk['visibility']);
        $this->assertSame('private', $disk['directory_visibility']);
        // Neither the public disk nor the one Laravel serves behind signed addresses (app/private)
        $this->assertSame(storage_path('app/personal-data-exports'), $disk['root']);
    }

    // One a day

    public function test_a_second_one_within_a_day_is_refused(): void
    {
        $user = UserModel::factory()->create();
        Carbon::setTestNow(Carbon::now()->startOfMinute());
        $this->readyExport($user);
        $availableAt = Carbon::now()->addDay();

        Carbon::setTestNow(Carbon::now()->addHours(23)->addMinutes(59));
        $refusal = $this->refusal($user);

        $this->assertSame(DataExportRefusal::TooSoon, $refusal?->reason);
        $this->assertSame($availableAt->getTimestamp(), $refusal->availableAt?->getTimestamp());
        $this->assertSame(1, PersonalDataExportModel::query()->count());
    }

    public function test_a_day_later_the_new_copy_takes_the_place_of_the_old_one(): void
    {
        $user = UserModel::factory()->create();
        $first = $this->readyExport($user);

        Carbon::setTestNow(Carbon::now()->addDay()->addSecond());
        $second = $this->readyExport($user);

        $this->assertNotSame($first->id, $second->id);
        $this->assertSame([$second->id], PersonalDataExportModel::query()->pluck('id')->all());
        $this->assertSame([$second->file], $this->filesOnDisk());
    }

    public function test_one_being_prepared_counts(): void
    {
        Queue::fake();
        $user = UserModel::factory()->create();
        $this->askForCopy($user);

        $this->assertSame(DataExportRefusal::TooSoon, $this->refusal($user)?->reason);
    }

    public function test_somebody_elses_does_not_count(): void
    {
        $this->readyExport(UserModel::factory()->create());

        $this->assertNull($this->refusal(UserModel::factory()->create()));
    }

    public function test_a_failed_one_does_not_count(): void
    {
        $user = UserModel::factory()->create();
        $this->offerPersonalData($this->failingSource());
        $this->askForCopy($user);
        $this->assertSame(DataExportStatus::Failed, PersonalDataExportModel::query()->sole()->status);

        $this->offerPersonalData(new FakePersonalDataSource('core.account'));

        $this->assertNull($this->refusal($user));
        $this->assertSame(DataExportStatus::Ready, PersonalDataExportModel::query()->sole()->status);
    }

    public function test_one_whose_file_the_server_lost_does_not_count(): void
    {
        $user = UserModel::factory()->create();
        $export = $this->readyExport($user);
        Storage::disk(DataExportFiles::DISK)->delete((string) $export->file);

        $state = $this->dataExports()->stateFor((string) $user->id);

        $this->assertTrue($state?->fileGone);
        $this->assertNull($state->copy);
        $this->assertNull($state->availableAt);
        $this->assertNull($this->refusal($user));
    }

    /** The mail that it was asked for is already on its way: another one says it will not come */
    public function test_a_queue_that_does_not_take_it_uses_up_nothing_and_tells_the_person(): void
    {
        $user = UserModel::factory()->create();
        Queue::shouldReceive('connection')->andThrow(new RuntimeException('down'));

        $this->assertSame(DataExportRefusal::Unavailable, $this->refusal($user)?->reason);
        $this->assertNull($this->dataExports()->nextRequestAt((string) $user->id));
        $this->assertSame(DataExportStatus::Failed, PersonalDataExportModel::query()->sole()->status);
        $this->assertSame([], $this->dataExports()->recentFailures()?->sources);
        Notification::assertSentToTimes($user, DataExportRequestedNotification::class, 1);
        Notification::assertSentToTimes($user, DataExportFailedNotification::class, 1);
    }

    public function test_the_mail_that_it_was_asked_for_goes_before_the_work(): void
    {
        $user = UserModel::factory()->create();
        $sentWhenQueued = null;
        Queue::shouldReceive('connection')->andReturnUsing(static function () use ($user, &$sentWhenQueued): never {
            $sentWhenQueued = Notification::sent($user, DataExportRequestedNotification::class)->count();

            throw new RuntimeException('down');
        });

        $this->refusal($user);

        $this->assertSame(1, $sentWhenQueued);
    }

    /** What is asked last is proved only for a request that would go ahead */
    public function test_the_second_factor_is_proved_only_once_nothing_else_refuses(): void
    {
        $user = UserModel::factory()->create();
        $proved = new ArrayObject;
        $prove = static fn () => $proved->append(true);
        $ask = fn (string $mark): ?DataExportRefusal => rescue(function () use ($user, $mark, $prove): null {
            $this->dataExports()->request((string) $user->id, $mark, $prove);

            return null;
        }, static fn (Throwable $exception): ?DataExportRefusal => $exception instanceof DataExportRefusedException ? $exception->reason : null, false);
        $mark = $this->passwordMark($user);

        $this->assertSame(DataExportRefusal::PasswordChanged, $ask(str_repeat('0', 64)));
        $this->assertCount(0, $proved);
        $this->assertNull($ask($mark));
        $this->assertCount(1, $proved);
        $this->assertSame(DataExportRefusal::TooSoon, $ask($mark));
        $this->assertCount(1, $proved);
    }

    public function test_a_second_factor_not_proved_registers_nothing(): void
    {
        $user = UserModel::factory()->create();

        try {
            $this->dataExports()->request((string) $user->id, $this->passwordMark($user), static fn (): never => throw new RuntimeException('wrong code'));
            $this->fail('Expected an exception');
        } catch (RuntimeException $exception) {
            $this->assertSame('wrong code', $exception->getMessage());
        }

        $this->assertSame(0, PersonalDataExportModel::query()->count());
        Notification::assertNothingSent();
    }

    public function test_no_active_account_no_copy(): void
    {
        $gone = UserModel::factory()->create();
        $gone->delete();
        $anonymized = UserModel::factory()->create(['anonymized_at' => now()]);

        $this->assertSame(DataExportRefusal::Unavailable, $this->refusal($gone)?->reason);
        $this->assertSame(DataExportRefusal::Unavailable, $this->refusal($anonymized)?->reason);
    }

    // Whose data

    public function test_the_address_goes_along_only_once_verified(): void
    {
        $seen = [];
        $this->offerPersonalData(new FakePersonalDataSource('core.account', export: function (PersonalDataSubject $subject) use (&$seen): PersonalDataExportDTO {
            $seen[] = [$subject->userId(), $subject->email()];

            return PersonalDataExportDTO::nothing();
        }));
        $verified = UserModel::factory()->create(['email' => 'Ana@Example.com', 'email_verified_at' => now()]);
        $unverified = UserModel::factory()->create(['email_verified_at' => null]);

        $this->readyExport($verified);
        $this->readyExport($unverified);

        $this->assertSame([[(string) $verified->id, 'ana@example.com'], [(string) $unverified->id, null]], $seen);
    }

    public function test_the_core_sources_make_a_copy_that_never_holds_another_one(): void
    {
        $this->app->forgetInstance(PersonalDataSourceRegistryInterface::class);
        $user = UserModel::factory()->create(['name' => 'Ana Muñoz']);
        $first = $this->readyExport($user);
        Carbon::setTestNow(Carbon::now()->addDays(2));

        $second = $this->readyExport($user);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open(Storage::disk(DataExportFiles::DISK)->path((string) $second->file), ZipArchive::RDONLY));
        $content = '';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $this->assertStringEndsNotWith('.zip', (string) $zip->getNameIndex($i));
            $content .= $zip->getFromIndex($i);
        }
        $zip->close();

        $this->assertStringContainsString('Ana Muñoz', $content);
        foreach ([$first, $second] as $export) {
            $this->assertStringNotContainsString(substr((string) $export->file, 0, 40), $content);
            $this->assertStringNotContainsString($export->id, $content);
        }
    }

    // The job

    public function test_the_job_is_encrypted_and_holds_the_request_only(): void
    {
        Queue::fake();
        $user = UserModel::factory()->create(['email' => 'ana@example.com']);
        $this->askForCopy($user);

        Queue::assertPushed(BuildDataExportJob::class, function (BuildDataExportJob $job) use ($user): bool {
            $this->assertContains(ShouldBeEncrypted::class, class_implements($job));
            $this->assertStringNotContainsString('ana@example.com', serialize($job));
            $this->assertStringNotContainsString((string) $user->id, serialize($job));
            $this->assertLessThan((int) config('queue.connections.database.retry_after'), $job->timeout);

            return true;
        });
    }

    public function test_running_it_twice_leaves_one_copy_and_one_mail(): void
    {
        $user = UserModel::factory()->create();
        $export = $this->readyExport($user);

        $this->app->call([new BuildDataExportJob($export->id), 'handle']);

        $this->assertSame([$export->file], $this->filesOnDisk());
        Notification::assertSentToTimes($user, DataExportReadyNotification::class, 1);
    }

    public function test_a_second_attempt_after_a_failed_one_hands_it_over_once(): void
    {
        $user = UserModel::factory()->create();
        $export = $this->queued($user);
        $attempts = 0;
        $this->offerPersonalData(new FakePersonalDataSource('core.account', export: static function () use (&$attempts): PersonalDataExportDTO {
            return ++$attempts === 1 ? throw new RuntimeException('down for a moment') : PersonalDataExportDTO::nothing();
        }));

        try {
            $this->app->call([new BuildDataExportJob($export->id), 'handle']);
            $this->fail('Expected an exception');
        } catch (PersonalDataArchiveException $exception) {
            $this->assertSame(['core.account'], $exception->failedSources);
        }
        $this->assertSame([], $this->filesOnDisk());
        Notification::assertNothingSent();

        $this->app->call([new BuildDataExportJob($export->id), 'handle']);

        $this->assertSame(DataExportStatus::Ready, $export->refresh()->status);
        $this->assertSame([$export->file], $this->filesOnDisk());
        Notification::assertSentToTimes($user, DataExportReadyNotification::class, 1);
        Notification::assertNotSentTo($user, DataExportFailedNotification::class);
    }

    /** A file the disk refuses to delete must not keep the next ones there */
    public function test_handing_one_over_takes_every_earlier_file(): void
    {
        $user = UserModel::factory()->create();
        $stuck = 'not-a-name.zip';
        $earlier = Str::random(40).'.zip';
        Storage::disk(DataExportFiles::DISK)->put($earlier, 'zip');
        foreach ([$stuck, $earlier] as $i => $file) {
            PersonalDataExportModel::query()->create(['user_id' => $user->id, 'status' => DataExportStatus::Ready, 'requested_at' => now()->subDays(3 - $i), 'ready_at' => now()->subDays(3 - $i), 'expires_at' => now()->addDay(), 'file' => $file]);
        }

        $export = $this->queued($user);
        $this->app->call([new BuildDataExportJob($export->id), 'handle']);

        $this->assertSame([$export->refresh()->file], $this->filesOnDisk());
    }

    public function test_an_account_gone_before_it_runs_gets_nothing(): void
    {
        $export = $this->queued($user = UserModel::factory()->create());
        // Straight in the table: the event that also clears the request must not be what saves it
        UserModel::query()->whereKey($user->id)->toBase()->update(['deleted_at' => now()]);

        $this->app->call([new BuildDataExportJob($export->id), 'handle']);

        $this->assertSame([], $this->filesOnDisk());
        $this->assertSame(0, PersonalDataExportModel::query()->count());
        Notification::assertNotSentTo($user, DataExportReadyNotification::class);
    }

    public function test_an_account_gone_while_it_is_prepared_gets_nothing(): void
    {
        $user = UserModel::factory()->create();
        $export = $this->queued($user);
        $this->offerPersonalData(new FakePersonalDataSource('core.account', export: static function () use ($user): PersonalDataExportDTO {
            UserModel::query()->whereKey($user->id)->toBase()->update(['deleted_at' => now()]);

            return PersonalDataExportDTO::nothing();
        }));

        $this->app->call([new BuildDataExportJob($export->id), 'handle']);

        $this->assertSame([], $this->filesOnDisk());
        Notification::assertNotSentTo($user, DataExportReadyNotification::class);
    }

    public function test_a_failing_source_hands_nothing_over_tells_the_person_and_names_the_source_to_the_administration(): void
    {
        $user = UserModel::factory()->create();
        $this->offerPersonalData(new FakePersonalDataSource('core.account'), $this->failingSource());

        $this->askForCopy($user);

        $export = PersonalDataExportModel::query()->sole();
        $this->assertSame(DataExportStatus::Failed, $export->status);
        $this->assertSame(['forum.posts'], $export->failed_sources);
        $this->assertSame([], $this->filesOnDisk());
        Notification::assertSentToTimes($user, DataExportFailedNotification::class, 1);
        Notification::assertNotSentTo($user, DataExportReadyNotification::class);

        $failures = $this->dataExports()->recentFailures();
        $this->assertSame(['forum.posts'], $failures?->sources);
        $this->assertSame($export->requested_at->getTimestamp(), $failures->lastAt->getTimestamp());
    }

    public function test_an_unexpected_failure_carries_nothing_of_the_person(): void
    {
        $user = UserModel::factory()->create();
        $export = $this->queued($user);
        $archive = Mockery::mock(PersonalDataArchiveBuilderInterface::class);
        $archive->shouldReceive('build')->andThrow(new RuntimeException('ana@example.com'));

        try {
            (new BuildDataExportJob($export->id))->handle($archive, new DataExportFiles, $this->app->make(DataExportNotices::class), $this->app->make(AccountPasswordMark::class), $this->app->make(SourceReadingWatch::class));
            $this->fail('Expected an exception');
        } catch (PersonalDataArchiveException $exception) {
            $this->assertStringNotContainsString('ana@example.com', (string) $exception);
            $this->assertStringContainsString(RuntimeException::class, $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }

        // Still pending: the queue tries again
        $this->assertSame(DataExportStatus::Pending, PersonalDataExportModel::query()->sole()->status);
    }

    /**
     * @return iterable<string, array{Throwable|null}>
     */
    public static function endsOfTheQueue(): iterable
    {
        yield 'it took too long' => [new TimeoutExceededException('ana@example.com')];
        yield 'its worker died every time' => [new MaxAttemptsExceededException('ana@example.com')];
        yield 'given up by hand' => [null];
    }

    /** None of them comes from a source, so there is none to name */
    #[DataProvider('endsOfTheQueue')]
    public function test_one_the_queue_gives_up_is_failed_and_the_person_told_once(?Throwable $exception): void
    {
        $user = UserModel::factory()->create();
        $export = $this->queued($user);

        (new BuildDataExportJob($export->id))->failed($exception);
        (new BuildDataExportJob($export->id))->failed($exception);

        $this->assertSame(DataExportStatus::Failed, $export->refresh()->status);
        $this->assertSame([], $export->failed_sources);
        Notification::assertSentToTimes($user, DataExportFailedNotification::class, 1);
        $this->assertNotNull($this->dataExports()->recentFailures());
        $this->assertNull($this->refusal($user), 'It does not count for the day.');
    }

    /** core#1093: each source is written down before it is read, since a process that dies says nothing after */
    public function test_it_says_which_source_it_is_reading_and_forgets_it_once_it_ends(): void
    {
        $user = UserModel::factory()->create();
        $seen = [];
        $note = static function () use (&$seen): PersonalDataExportDTO {
            $seen[] = PersonalDataExportModel::query()->sole()->reading_source;

            return PersonalDataExportDTO::nothing();
        };
        $this->offerPersonalData(new FakePersonalDataSource('core.account', export: $note), new FakePersonalDataSource('forum.posts', export: $note));

        $this->askForCopy($user);

        $this->assertSame(['core.account', 'forum.posts'], $seen);
        $export = PersonalDataExportModel::query()->sole();
        $this->assertSame(DataExportStatus::Ready, $export->status);
        $this->assertNull($export->reading_source);
    }

    /**
     * @return iterable<string, array{Closure(PersonalDataExportModel): void}>
     */
    public static function waysToDie(): iterable
    {
        yield 'out of memory, every time' => [static fn (PersonalDataExportModel $export) => (new BuildDataExportJob($export->id))->failed(new MaxAttemptsExceededException('x'))];
        yield 'out of time' => [static fn (PersonalDataExportModel $export) => (new BuildDataExportJob($export->id))->failed(new TimeoutExceededException('x'))];
        yield 'with nobody to say it' => [static function (PersonalDataExportModel $export): void {
            $export->forceFill(['requested_at' => now()->subHours(DataExportRules::ABANDONED_AFTER_HOURS + 1)])->save();
            app(DataExportsInterface::class)->prune();
        }];
    }

    /**
     * @param  Closure(PersonalDataExportModel): void  $die
     */
    #[DataProvider('waysToDie')]
    public function test_one_that_dies_tells_the_administration_where_it_stopped(Closure $die): void
    {
        $user = UserModel::factory()->create();
        $export = $this->queued($user);
        $export->forceFill(['reading_source' => 'forum.posts'])->save();

        $die($export);

        $this->assertSame(DataExportStatus::Failed, $export->refresh()->status);
        $failures = $this->dataExports()->recentFailures();
        $this->assertSame(['forum.posts'], $failures?->stoppedAt);
        $this->assertSame([], $failures->sources, 'It did not say that it fails.');
        Notification::assertSentToTimes($user, DataExportFailedNotification::class, 1);
    }

    /** Each attempt starts over: what the first one died reading has nothing to do with a full disk later */
    public function test_an_attempt_forgets_where_an_earlier_one_died(): void
    {
        $user = UserModel::factory()->create();
        $export = $this->queued($user);
        $export->forceFill(['reading_source' => 'forum.posts'])->save();
        $archive = Mockery::mock(PersonalDataArchiveBuilderInterface::class);
        $archive->shouldReceive('build')->once()->andThrow(PersonalDataArchiveException::notWritten('content'));
        $this->app->instance(PersonalDataArchiveBuilderInterface::class, $archive);
        $job = new BuildDataExportJob($export->id);

        try {
            $this->app->call($job->handle(...));
            $this->fail('The attempt had to fail.');
        } catch (PersonalDataArchiveException $exception) {
            $job->failed($exception);
        }

        $this->assertSame(DataExportStatus::Failed, $export->refresh()->status);
        $failures = $this->dataExports()->recentFailures();
        $this->assertSame([], $failures?->stoppedAt);
        $this->assertSame([], $failures->sources);
    }

    /** core#1155: a store that fails for a moment costs an attempt, never the file nor the copy */
    public function test_a_file_that_cannot_be_read_for_a_moment_is_in_the_copy_of_the_next_attempt(): void
    {
        $user = UserModel::factory()->create();
        $export = $this->queued($user);
        $tries = 0;
        $file = new PersonalDataAttachmentDTO('foto.jpg', 'image/jpeg', 5, static function () use (&$tries): StreamInterface {
            $tries++;

            return $tries === 1 ? throw new RuntimeException('down') : Utils::streamFor('photo');
        });
        $this->offerPersonalData(new FakePersonalDataSource('surveys.answers', export: static fn (): PersonalDataExportDTO => new PersonalDataExportDTO(['answers' => [1]], [new PersonalDataRecordDTO('Respuesta', [], [$file])])));

        try {
            $this->app->call((new BuildDataExportJob($export->id))->handle(...));
            $this->fail('The first attempt had to fail.');
        } catch (PersonalDataArchiveException $exception) {
            $this->assertSame(['surveys.answers'], $exception->failedSources);
        }

        $this->assertSame(DataExportStatus::Pending, $export->refresh()->status, 'The queue tries again.');
        $this->assertSame([], $this->filesOnDisk());

        $this->app->call((new BuildDataExportJob($export->id))->handle(...));

        $this->assertSame(DataExportStatus::Ready, $export->refresh()->status);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($this->app->make(DataExportFiles::class)->pathForNew((string) $export->file), ZipArchive::RDONLY));
        $this->assertSame('photo', $zip->getFromName('archivos/surveys.answers/foto.jpg'));
        $zip->close();
        $this->assertNull($export->reading_source);
        Notification::assertNotSentTo($user, DataExportFailedNotification::class);
    }

    /** What an attempt says is what failed: the source it had got to is to blame for nothing */
    public function test_an_attempt_that_fails_without_dying_blames_only_what_failed(): void
    {
        $user = UserModel::factory()->create();
        $this->offerPersonalData($this->failingSource(), new FakePersonalDataSource('surveys.answers'));

        $this->askForCopy($user);

        $failures = $this->dataExports()->recentFailures();
        $this->assertSame(['forum.posts'], $failures?->sources);
        $this->assertSame([], $failures->stoppedAt);
    }

    public function test_one_the_queue_gives_up_after_another_worker_handed_it_over_stays_ready(): void
    {
        $user = UserModel::factory()->create();
        $export = $this->readyExport($user);

        (new BuildDataExportJob($export->id))->failed(new MaxAttemptsExceededException('x'));

        $this->assertSame(DataExportStatus::Ready, $export->refresh()->status);
        Notification::assertNotSentTo($user, DataExportFailedNotification::class);
    }

    // Letting it go

    public function test_deactivating_the_account_takes_its_copies(): void
    {
        $this->assertGoesWithTheAccount(static fn (UserModel $user) => $user->delete());
    }

    public function test_anonymizing_the_account_takes_its_copies(): void
    {
        // The real sources, so the erasure goes through the one that knows about the copies
        $this->app->forgetInstance(PersonalDataSourceRegistryInterface::class);

        $this->assertGoesWithTheAccount(fn (UserModel $user) => $this->app->make(UserServiceInterface::class)->anonymize((string) $user->id));
    }

    /**
     * The mail tells whoever did not ask to change the password: that must take the copy from somebody
     * who still has a session open.
     *
     * @return iterable<string, array{string}>
     */
    public static function passwordChanges(): iterable
    {
        yield 'from the profile' => ['profile'];
        yield 'with the link of a forgotten one' => ['reset'];
        yield 'by the administration' => ['panel'];
    }

    #[DataProvider('passwordChanges')]
    public function test_changing_the_password_takes_the_ready_copy_and_the_one_being_prepared(string $how): void
    {
        $user = UserModel::factory()->create();
        $other = $this->readyExport(UserModel::factory()->create());
        $this->readyExport($user);
        $pending = $this->queued($user);

        match ($how) {
            'profile' => $this->app->make(AuthServiceInterface::class)->changePassword((string) $user->id, 'password', 'another-password-1'),
            'reset' => $this->app->make(AuthServiceInterface::class)->resetPassword(Password::createToken($user), $user->email, 'another-password-1'),
            default => $this->changePasswordFromThePanel($user),
        };

        $this->assertTrue(Hash::check('another-password-1', (string) $user->refresh()->password));
        $this->assertSame([$other->file], $this->filesOnDisk());
        $own = PersonalDataExportModel::query()->where('user_id', $user->id)->get();
        $this->assertSame([DataExportStatus::Withdrawn, DataExportStatus::Withdrawn], $own->pluck('status')->all());
        $this->assertSame([null, null], $own->pluck('file')->all());

        // It still counts for the day: otherwise changing the password would give the turn back
        $this->assertSame(DataExportRefusal::TooSoon, $this->refusal($user)?->reason);
        $state = $this->dataExports()->stateFor((string) $user->id);
        $this->assertSame(DataExportStatus::Withdrawn, $state?->status);
        $this->assertNull($state->copy);

        // The one that was being prepared finds nobody waiting
        $this->app->call([new BuildDataExportJob($pending->id), 'handle']);
        $this->assertSame([$other->file], $this->filesOnDisk());
    }

    public function test_a_withdrawn_one_leaves_no_trace_after_a_week_nor_an_alarm_for_the_administration(): void
    {
        $user = UserModel::factory()->create();
        $this->readyExport($user);
        $this->changePassword($user);
        $this->assertSame(DataExportStatus::Withdrawn, PersonalDataExportModel::query()->sole()->status);
        $this->assertNull($this->dataExports()->recentFailures());

        Carbon::setTestNow(Carbon::now()->addDay()->addSecond());
        $this->assertNull($this->dataExports()->nextRequestAt((string) $user->id));

        Carbon::setTestNow(Carbon::now()->addDays(7));
        $this->dataExports()->prune();
        $this->assertSame(0, PersonalDataExportModel::query()->count());
    }

    /** Not handed over by the server's fault: a new password must not make it count for the day */
    public function test_a_copy_whose_file_was_already_lost_is_not_withdrawn(): void
    {
        $user = UserModel::factory()->create();
        $export = $this->readyExport($user);
        Storage::disk(DataExportFiles::DISK)->delete((string) $export->file);

        $this->changePassword($user);
        $this->dataExports()->prune();

        $this->assertTrue($this->dataExports()->stateFor((string) $user->id)?->fileGone);
        $this->assertNull($this->refusal($user));
    }

    public function test_a_new_password_that_could_not_take_them_leaves_them_useless_and_the_cleaning_finishes(): void
    {
        $user = UserModel::factory()->create();
        $export = $this->readyExport($user);
        $pending = $this->queued($user);
        $this->changePasswordWithoutWithdrawing($user);
        $this->assertSame(DataExportStatus::Ready, $export->refresh()->status);
        $this->assertCount(1, $this->filesOnDisk());

        $this->assertNull($this->dataExports()->open((string) $user->id, $export->id));
        $state = $this->dataExports()->stateFor((string) $user->id);
        $this->assertSame(DataExportStatus::Withdrawn, $state?->status);
        $this->assertNull($state->copy);
        $this->assertFalse($state->fileGone);
        $this->assertSame(DataExportRefusal::TooSoon, $this->refusal($user)?->reason);
        $this->app->call([new BuildDataExportJob($pending->id), 'handle']);
        $this->assertSame([$export->file], $this->filesOnDisk());
        Notification::assertSentToTimes($user, DataExportReadyNotification::class, 1);

        $this->dataExports()->prune();

        $this->assertSame([], $this->filesOnDisk());
        $this->assertSame([DataExportStatus::Withdrawn, DataExportStatus::Withdrawn], PersonalDataExportModel::query()->pluck('status')->all());
        Notification::assertNotSentTo($user, DataExportFailedNotification::class);
    }

    public function test_the_cleaning_leaves_what_was_asked_for_with_the_new_password(): void
    {
        $user = UserModel::factory()->create();
        $old = $this->readyExport($user);
        $this->changePasswordWithoutWithdrawing($user);
        PersonalDataExportModel::query()->whereKey($old->id)->update(['requested_at' => now()->subDays(2)]);
        $new = $this->queued($user->refresh());

        $this->dataExports()->prune();

        $this->assertSame(DataExportStatus::Withdrawn, $old->refresh()->status);
        $this->assertSame(DataExportStatus::Pending, $new->refresh()->status);
        $this->app->call([new BuildDataExportJob($new->id), 'handle']);
        $this->assertSame(DataExportStatus::Ready, $new->refresh()->status);
    }

    public function test_what_tells_the_password_changed_is_never_shown(): void
    {
        $user = UserModel::factory()->create();
        $export = $this->readyExport($user);

        $this->assertNotNull($export->password_mark);
        $this->assertStringNotContainsString((string) $user->password, $export->password_mark);
        $this->assertArrayNotHasKey('password_mark', $export->toArray());
    }

    public function test_a_wrong_password_or_link_takes_nothing(): void
    {
        $user = UserModel::factory()->create();
        $this->readyExport($user);
        $auth = $this->app->make(AuthServiceInterface::class);

        $this->assertFalse($auth->changePassword((string) $user->id, 'not-it', 'another-password-1'));
        $this->assertFalse($auth->resetPassword('not-a-token', $user->email, 'another-password-1'));

        $this->assertCount(1, $this->filesOnDisk());
    }

    public function test_a_failure_letting_them_go_stops_nothing_and_the_cleaning_finishes_it(): void
    {
        $user = UserModel::factory()->create();
        $this->readyExport($user);
        $broken = Mockery::mock(DataExportsInterface::class);
        $broken->shouldReceive('forget')->once()->andThrow(new RuntimeException('down'));
        $working = $this->dataExports();
        $this->app->bind(DataExportsInterface::class, static fn (): DataExportsInterface => $broken);

        $user->delete();
        $this->assertCount(1, $this->filesOnDisk());

        $working->prune();
        $this->assertSame([], $this->filesOnDisk());
        $this->assertSame(0, PersonalDataExportModel::query()->count());
    }

    public function test_it_goes_with_its_file_after_a_week(): void
    {
        $user = UserModel::factory()->create();
        $export = $this->readyExport($user);

        Carbon::setTestNow($export->expires_at?->copy()->subSecond());
        $this->artisanCommand('personal-data:prune-exports')->assertSuccessful();
        $this->assertCount(1, $this->filesOnDisk());

        Carbon::setTestNow($export->expires_at?->copy());
        $this->artisanCommand('personal-data:prune-exports')->assertSuccessful();
        $this->assertSame([], $this->filesOnDisk());
        $this->assertSame(0, PersonalDataExportModel::query()->count());
    }

    public function test_a_failed_one_waits_a_week_for_the_administration(): void
    {
        $this->offerPersonalData($this->failingSource());
        $this->askForCopy(UserModel::factory()->create());

        Carbon::setTestNow(Carbon::now()->addDays(6));
        $this->dataExports()->prune();
        $this->assertNotNull($this->dataExports()->recentFailures());

        Carbon::setTestNow(Carbon::now()->addDays(2));
        $this->dataExports()->prune();
        $this->assertNull($this->dataExports()->recentFailures());
    }

    public function test_a_request_whose_job_was_lost_is_given_up_and_the_person_told(): void
    {
        $user = UserModel::factory()->create();
        $this->queued($user);

        Carbon::setTestNow(Carbon::now()->addHours(25));
        $this->dataExports()->prune();
        $this->dataExports()->prune();

        $this->assertSame(DataExportStatus::Failed, PersonalDataExportModel::query()->sole()->status);
        Notification::assertSentToTimes($user, DataExportFailedNotification::class, 1);
        $this->assertNull($this->dataExports()->nextRequestAt((string) $user->id));
    }

    public function test_what_a_dead_process_left_is_cleaned_and_a_live_one_is_not_touched(): void
    {
        $known = $this->readyExport(UserModel::factory()->create());
        $disk = Storage::disk(DataExportFiles::DISK);
        $old = Str::random(40).'.zip';
        $recent = Str::random(40).'.zip';
        $disk->put($old, 'x');
        $disk->put($recent, 'x');
        $disk->put('.work-old/index.html', 'x');
        $disk->put('.work-recent/index.html', 'x');
        $disk->put('notes.txt', 'x');
        foreach ([$old, '.work-old', 'notes.txt', (string) $known->file] as $entry) {
            touch($disk->path($entry), time() - 3 * 3600);
        }

        $pruned = $this->dataExports()->prune();

        $this->assertSame(['exports' => 0, 'files' => 2], $pruned);
        $left = $this->filesOnDisk();
        sort($left);
        $expected = ['.work-recent', 'notes.txt', $recent, (string) $known->file];
        sort($expected);
        $this->assertSame($expected, $left);
    }

    private function changePassword(UserModel $user): void
    {
        $this->assertTrue($this->app->make(AuthServiceInterface::class)->changePassword((string) $user->id, 'password', 'another-password-1'));
    }

    /** What is left when the database or the disk fails right then */
    private function changePasswordWithoutWithdrawing(UserModel $user): void
    {
        $broken = Mockery::mock(DataExportsInterface::class);
        $broken->shouldReceive('withdraw')->once()->andThrow(new RuntimeException('down'));
        $this->app->bind(DataExportsInterface::class, static fn (): DataExportsInterface => $broken);

        try {
            $this->changePassword($user);
        } finally {
            $this->app->bind(DataExportsInterface::class, DataExports::class);
        }
    }

    private function changePasswordFromThePanel(UserModel $user): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        Livewire::test(EditUser::class, ['record' => $user->id])
            ->fillForm(['password' => 'another-password-1'])
            ->call('save')
            ->assertHasNoFormErrors();
    }

    private function assertGoesWithTheAccount(Closure $leave): void
    {
        $user = UserModel::factory()->create();
        $other = $this->readyExport(UserModel::factory()->create());
        $this->readyExport($user);

        $leave($user);

        $this->assertSame([$other->id], PersonalDataExportModel::query()->pluck('id')->all());
        $this->assertSame([$other->file], $this->filesOnDisk());
    }

    private function queued(UserModel $user): PersonalDataExportModel
    {
        return PersonalDataExportModel::query()->create(['user_id' => $user->id, 'status' => DataExportStatus::Pending, 'requested_at' => now(), 'password_mark' => $this->passwordMark($user)]);
    }

    private function failingSource(): FakePersonalDataSource
    {
        return new FakePersonalDataSource('forum.posts', export: static fn (): PersonalDataExportDTO => throw new RuntimeException('ana@example.com'));
    }

    private function refusal(UserModel $user): ?DataExportRefusedException
    {
        try {
            $this->askForCopy($user);

            return null;
        } catch (DataExportRefusedException $exception) {
            return $exception;
        }
    }
}
