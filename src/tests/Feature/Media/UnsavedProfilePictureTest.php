<?php

declare(strict_types=1);

namespace Tests\Feature\Media;

use App\Application\Authorization\Services\MemberRoleServiceInterface;
use App\Application\Services\ImageOptimizationServiceInterface;
use App\Application\Services\UserServiceInterface;
use App\Filament\Resources\UserResource\Pages\CreateUser;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Infrastructure\Media\Jobs\DeleteProfilePictureJob;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Authorization\CreatesUsersWithPermissions;
use Tests\Support\Images\ImageFixtures;
use Tests\TestCase;

/**
 * A picture is stored before the account is saved (core#1095): one no account ends up with must not stay
 * published, where nobody would ever see it nor delete it.
 */
final class UnsavedProfilePictureTest extends TestCase
{
    use CreatesUsersWithPermissions;
    use RefreshDatabase;

    private const string OLD = 'users/0193/old.jpg';

    private const string OTHER = 'users/0193/other.jpg';

    private Filesystem $images;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->images = Storage::fake('images');
        $this->images->put(self::OLD, 'old');
    }

    /**
     * @param  array<string, string>  $fields
     */
    #[DataProvider('profileForms')]
    public function test_a_profile_that_cannot_be_saved_keeps_only_the_picture_it_had(array $fields): void
    {
        $user = $this->account();
        $this->savingFails();

        $this->actingAs($user)->post(route('profile.update'), [...$fields, 'avatar' => $this->jpeg()])->assertServerError();

        $this->assertSame(self::OLD, $user->refresh()->avatar_public_id);
        $this->assertStored(self::OLD);
    }

    /**
     * @param  array<string, string>  $fields
     */
    #[DataProvider('profileForms')]
    public function test_of_two_uploads_at_once_only_the_one_the_account_keeps_stays(array $fields): void
    {
        $user = $this->account();
        $this->actingAs($user);
        $this->onceStored(fn () => $this->saveAnotherUpload($user));

        $this->post(route('profile.update'), [...$fields, 'avatar' => $this->jpeg()])->assertRedirect();

        $kept = (string) $user->refresh()->avatar_public_id;
        $this->assertNotContains($kept, [self::OLD, self::OTHER]);
        $this->assertStored($kept);
    }

    /**
     * @param  array<string, string>  $fields
     */
    #[DataProvider('profileForms')]
    public function test_an_account_anonymized_meanwhile_gets_nothing_back(array $fields): void
    {
        $user = $this->account();
        $this->actingAs($user);
        $this->whileUploading(static fn (): mixed => app(UserServiceInterface::class)->anonymize((string) $user->id));

        $this->post(route('profile.update'), [...$fields, 'avatar' => $this->jpeg()]);

        $row = UserModel::withTrashed()->findOrFail($user->id);
        $this->assertNotNull($row->anonymized_at);
        $this->assertNull($row->avatar_public_id);
        $this->assertNotSame('Ana García', $row->name);
        $this->assertStored();
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function profileForms(): iterable
    {
        yield 'the picture alone' => [[]];
        yield 'with the account fields' => [['name' => 'Ana García', 'display_name' => 'Ana', 'email' => 'ana@example.com']];
    }

    #[DataProvider('failingStores')]
    public function test_a_store_that_keeps_the_file_and_says_it_failed_keeps_none(bool $throws): void
    {
        $user = $this->account();
        $images = $this->images;
        $disk = Mockery::mock($images)->makePartial();
        $disk->shouldReceive('put')->andReturnUsing(static function (string $path, string $contents) use ($images, $throws): bool {
            $images->put($path, $contents);

            return $throws ? throw new RuntimeException('No answer') : false;
        });
        Storage::set('images', $disk);

        $this->actingAs($user)->post(route('profile.update'), ['avatar' => $this->jpeg()])->assertServerError();

        $this->assertSame(self::OLD, $user->refresh()->avatar_public_id);
        $this->assertStored(self::OLD);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function failingStores(): iterable
    {
        yield 'it throws' => [true];
        yield 'it answers no' => [false];
    }

    public function test_a_panel_form_refused_for_its_roles_goes_back_to_the_picture_it_had(): void
    {
        $this->signInAsEditor();
        $user = $this->account();

        $page = Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
            ->fillForm(['avatar_public_id' => [$this->jpeg()], 'roles' => ['member', 'admin']])
            ->call('save')
            ->assertNotified(__('filament.users.notifications.pictureNotSaved'));

        $this->assertStored(self::OLD);

        // Saved again without that role: the form no longer names the deleted file
        $page->fillForm(['roles' => ['member']])->call('save')->assertHasNoFormErrors();

        $this->assertSame(self::OLD, $user->refresh()->avatar_public_id);
        $this->assertStored(self::OLD);
    }

    public function test_a_new_account_refused_for_its_roles_leaves_no_picture(): void
    {
        $this->signInAsEditor();
        $account = ['name' => 'Ana García', 'email' => 'ana@example.com', 'password' => 'secret-password'];

        $page = Livewire::test(CreateUser::class)
            ->fillForm([...$account, 'avatar_public_id' => [$this->jpeg()], 'roles' => ['member', 'admin']])
            ->call('create')
            ->assertNotified(__('filament.users.notifications.pictureNotSaved'));

        $this->assertStored(self::OLD);

        $page->fillForm(['roles' => ['member']])->call('create')->assertHasNoFormErrors();

        $this->assertNull(UserModel::query()->where('email', 'ana@example.com')->sole()->avatar_public_id);
    }

    public function test_a_panel_save_that_fails_leaves_no_picture(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        $user = $this->account();
        $page = Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])->fillForm(['avatar_public_id' => [$this->jpeg()]]);
        $this->savingFails();

        try {
            $page->call('save');
            $this->fail('The save did not fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Not saved', $exception->getMessage());
        }

        $this->assertStored(self::OLD);
    }

    public function test_a_field_refused_once_the_picture_is_stored_goes_back_to_the_one_it_had(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        $user = $this->account();
        UserModel::updating(static function (UserModel $saving): void {
            if ($saving->isDirty('avatar_public_id')) {
                throw ValidationException::withMessages(['data.avatar_public_id' => 'Not this one']);
            }
        });

        // The form stays open, as with any other error of a field
        $page = Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
            ->fillForm(['avatar_public_id' => [$this->jpeg()]])
            ->call('save')
            ->assertHasErrors('data.avatar_public_id')
            ->assertNotified(__('filament.users.notifications.pictureNotSaved'));
        $page->fillForm(['display_name' => 'Ana'])->call('save')->assertHasNoFormErrors();

        $this->assertSame(self::OLD, $user->refresh()->avatar_public_id);
        $this->assertStored(self::OLD);
    }

    public function test_an_account_anonymized_while_the_panel_saves_leaves_no_picture(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        $user = $this->account();
        $page = Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])->fillForm(['avatar_public_id' => [$this->jpeg()]]);
        $this->whileUploading(static fn (): mixed => app(UserServiceInterface::class)->anonymize((string) $user->id));

        $page->call('save')
            ->assertNotified(__('filament.users.notifications.anonymizedNotSaved'))
            ->assertNotNotified(__('filament.users.notifications.pictureNotSaved'));

        $this->assertStored();
    }

    public function test_a_picture_uploaded_while_the_panel_saves_another_goes(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        $user = $this->account();
        $page = Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])->fillForm(['avatar_public_id' => [$this->jpeg()]]);
        $this->whileUploading(fn () => $this->saveAnotherUpload($user));

        $page->call('save')->assertHasNoFormErrors();

        $kept = (string) $user->refresh()->avatar_public_id;
        $this->assertNotContains($kept, [self::OLD, self::OTHER]);
        $this->assertStored($kept);
    }

    public function test_a_saved_picture_queues_no_deletion_of_its_own(): void
    {
        Queue::fake([DeleteProfilePictureJob::class]);
        $this->actingAs(UserModel::factory()->admin()->create());
        $user = $this->account();

        Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
            ->fillForm(['avatar_public_id' => [$this->jpeg()]])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotNotified(__('filament.users.notifications.pictureNotSaved'));

        // Only the one it replaced
        Queue::assertPushedTimes(DeleteProfilePictureJob::class, 1);
        Queue::assertPushed(DeleteProfilePictureJob::class, static fn (DeleteProfilePictureJob $job): bool => $job->storedPath === self::OLD);
    }

    private function account(): UserModel
    {
        $user = UserModel::factory()->create(['avatar_public_id' => self::OLD]);
        app(MemberRoleServiceInterface::class)->assignTo($user);

        return $user;
    }

    private function signInAsEditor(): void
    {
        RoleModel::query()->firstOrCreate(['name' => 'admin'], ['display_name' => 'Administrator']);
        $this->actingAs($this->editorWithPermissions(['users.view_any', 'users.view', 'users.create', 'users.update', 'users.assign_roles']));
    }

    private function jpeg(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('avatar.jpg', ImageFixtures::jpeg());
    }

    private function savingFails(): void
    {
        UserModel::updating(static fn (): never => throw new RuntimeException('Not saved'));
    }

    /**
     * What another request committed while this one waited for the account's row.
     */
    private function saveAnotherUpload(UserModel $user): void
    {
        $this->images->delete(self::OLD);
        $this->images->put(self::OTHER, 'other');
        DB::table('users')->where('id', $user->id)->update(['avatar_public_id' => self::OTHER]);
    }

    /**
     * @param  Closure(): mixed  $happens
     */
    private function whileUploading(Closure $happens): void
    {
        $this->mock(ImageOptimizationServiceInterface::class)
            ->shouldReceive('optimize')->once()
            ->andReturnUsing(static function (string $contents) use ($happens): string {
                $happens();

                return $contents;
            });
    }

    /**
     * Once the new picture is stored, before the account is written.
     *
     * @param  Closure(): mixed  $happens
     */
    private function onceStored(Closure $happens): void
    {
        $done = false;
        DB::listen(function (QueryExecuted $query) use ($happens, &$done): void {
            // The first time the account is asked for since, whatever the save asks
            if ($done || ! str_contains($query->sql, 'from "users"') || $this->newPictures() === []) {
                return;
            }

            $done = true;
            $happens();
        });
    }

    /**
     * @return list<string>
     */
    private function newPictures(): array
    {
        return array_values(array_diff($this->pictures(), [self::OLD, self::OTHER]));
    }

    /**
     * @return list<string>
     */
    private function pictures(): array
    {
        return array_values(array_filter($this->images->allFiles(), static fn (string $path): bool => ! str_starts_with($path, 'livewire-tmp/')));
    }

    private function assertStored(string ...$paths): void
    {
        $this->assertSame($paths, $this->pictures());
    }
}
