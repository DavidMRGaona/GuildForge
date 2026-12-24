<?php

declare(strict_types=1);

namespace Tests\Feature\AccountDeletion;

use App\Application\AccountDeletion\DTOs\AccountDeletionDTO;
use App\Application\AccountDeletion\Services\AccountDeletionInterface;
use App\Application\AccountDeletion\Services\DueAccountDeletionsInterface;
use App\Application\PersonalData\Services\PersonalDataReaderInterface;
use App\Application\PersonalData\Services\PersonalDataSourceRegistryInterface;
use App\Domain\AccountDeletion\Enums\AccountDeletionReason;
use App\Domain\PersonalData\Exceptions\DataExportRefusedException;
use App\Domain\PersonalData\Exports\DataExportRefusal;
use App\Domain\PersonalData\Exports\DataExportStatus;
use App\Infrastructure\Persistence\Eloquent\Models\PersonalDataExportModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\Exports\BuildDataExportJob;
use App\Infrastructure\PersonalData\Exports\DataExportFiles;
use App\Notifications\PersonalData\DataExportReadyNotification;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\PersonalData\PreparesDataExports;
use Tests\TestCase;

/**
 * An account on its way out (core#1057) and the copies of its data (core#1058), with the core's own
 * sources: only looking at what a deletion means takes no copy away, asking for it takes them all.
 */
final class AccountDeletionDataExportsTest extends TestCase
{
    use LazilyRefreshDatabase;
    use PreparesDataExports;

    protected function setUp(): void
    {
        parent::setUp();

        // The migrations first, under the real clock: some stamp the time, which later test classes compare with now
        DB::table('users')->exists();
        Carbon::setTestNow('2026-12-22 10:00:00');
        Notification::fake();
        $this->useDataExportsDisk();
        // The real sources, the one that knows about the copies included
        $this->app->forgetInstance(PersonalDataSourceRegistryInterface::class);
        $this->app->forgetInstance(PersonalDataReaderInterface::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_looking_at_what_it_means_takes_no_copy_away(): void
    {
        $user = UserModel::factory()->create();
        $export = $this->readyExport($user);

        $this->app->make(AccountDeletionInterface::class)->preview((string) $user->id);

        $this->assertSame([$export->file], $this->filesOnDisk());
        $this->assertNotNull($this->dataExports()->open((string) $user->id, $export->id)?->stream);
    }

    public function test_asking_for_it_takes_the_ready_copy_and_the_one_being_prepared(): void
    {
        $user = UserModel::factory()->create();
        $ready = $this->readyExport($user);
        $pending = $this->pendingExport($user);
        $other = $this->readyExport(UserModel::factory()->create());

        $this->leave($user);

        $this->assertSame([$other->id], PersonalDataExportModel::query()->pluck('id')->all());
        $this->assertSame([$other->file], $this->filesOnDisk());
        $this->assertNull($this->dataExports()->open((string) $user->id, $ready->id));

        // Its job was already queued
        $this->app->call([new BuildDataExportJob($pending->id), 'handle']);
        $this->assertSame([$other->file], $this->filesOnDisk());
        Notification::assertSentToTimes($user, DataExportReadyNotification::class, 1);
    }

    public function test_no_copy_can_be_asked_for_while_it_waits(): void
    {
        $user = UserModel::factory()->create();
        $this->leave($user);

        try {
            $this->askForCopy($user);
            $this->fail('An account on its way out got a copy.');
        } catch (DataExportRefusedException $exception) {
            $this->assertSame(DataExportRefusal::Unavailable, $exception->reason);
        }
        $this->assertDatabaseCount('personal_data_exports', 0);
    }

    public function test_cancelling_it_brings_no_copy_back_and_another_can_be_asked_for_at_once(): void
    {
        $user = UserModel::factory()->create();
        $export = $this->readyExport($user);
        $deletion = $this->leave($user);

        $this->assertTrue($this->app->make(AccountDeletionInterface::class)->cancel($deletion->id));

        $this->assertNull($this->dataExports()->open((string) $user->id, $export->id));
        $this->assertNull($this->dataExports()->stateFor((string) $user->id)?->copy);
        $this->assertSame([], $this->filesOnDisk());

        // The one that went with the deletion does not count for the day
        $again = $this->readyExport($user);
        $this->assertSame(DataExportStatus::Ready, $again->status);
        $this->assertSame([$again->file], $this->filesOnDisk());
    }

    public function test_the_erasure_takes_a_copy_that_could_not_go_when_it_was_asked_for(): void
    {
        $user = UserModel::factory()->create();
        $this->leave($user);
        $file = $this->app->make(DataExportFiles::class)->newName();
        Storage::disk(DataExportFiles::DISK)->put($file, 'zip');
        $this->pendingExport($user)->update(['status' => DataExportStatus::Ready, 'ready_at' => now(), 'expires_at' => now()->addMonth(), 'file' => $file]);

        Carbon::setTestNow('2027-01-06 10:00:00');
        $this->assertSame(1, $this->app->make(DueAccountDeletionsInterface::class)->complete()->completed);

        $this->assertDatabaseCount('personal_data_exports', 0);
        $this->assertSame([], $this->filesOnDisk());
    }

    private function leave(UserModel $user): AccountDeletionDTO
    {
        return $this->app->make(AccountDeletionInterface::class)->request((string) $user->id, AccountDeletionReason::OwnRequest)->deletion;
    }

    private function pendingExport(UserModel $user): PersonalDataExportModel
    {
        return PersonalDataExportModel::query()->create([
            'user_id' => $user->id,
            'status' => DataExportStatus::Pending,
            'requested_at' => now(),
            'password_mark' => $this->passwordMark($user),
        ]);
    }
}
