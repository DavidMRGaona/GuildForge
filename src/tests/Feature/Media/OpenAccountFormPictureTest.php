<?php

declare(strict_types=1);

namespace Tests\Feature\Media;

use App\Application\Authorization\Services\MemberRoleServiceInterface;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Component;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\Authorization\CreatesUsersWithPermissions;
use Tests\Support\Images\ImageFixtures;
use Tests\TestCase;

/**
 * The user form sends the picture it read when it was opened (core#1139): one the account has got since then
 * must not be undone by saving something else.
 */
final class OpenAccountFormPictureTest extends TestCase
{
    use CreatesUsersWithPermissions;
    use RefreshDatabase;

    private const string OLD = 'users/0193/old.jpg';

    private const string NEW = 'users/0193/new.jpg';

    private Filesystem $images;

    protected function setUp(): void
    {
        parent::setUp();

        $this->images = Storage::fake('images');
        $this->actingAs(UserModel::factory()->admin()->create());
    }

    public function test_a_picture_changed_since_the_form_was_opened_stays(): void
    {
        $user = $this->accountWith(self::OLD);
        $page = $this->open($user);
        $this->changesTo(self::NEW, $user);

        $page->fillForm(['display_name' => 'Ana'])->call('save')->assertHasNoFormErrors();

        $this->assertPicture(self::NEW, $user);
        $this->assertSame('Ana', $user->display_name);
        $this->assertSame([self::NEW], array_values((array) $page->get('data.avatar_public_id')), 'The form shows it now.');
    }

    public function test_the_first_picture_of_an_account_stays_as_well(): void
    {
        $user = $this->accountWith(null);
        $page = $this->open($user);
        $this->changesTo(self::NEW, $user);

        $page->fillForm(['display_name' => 'Ana'])->call('save')->assertHasNoFormErrors();

        $this->assertPicture(self::NEW, $user);
    }

    public function test_so_it_does_after_uploading_one_in_the_same_form(): void
    {
        $user = $this->accountWith(self::OLD);
        $page = $this->open($user)->fillForm(['avatar_public_id' => [$this->jpeg()]])->call('save')->assertHasNoFormErrors();
        $this->changesTo(self::NEW, $user);

        $page->fillForm(['display_name' => 'Ana'])->call('save')->assertHasNoFormErrors();

        $this->assertPicture(self::NEW, $user);
    }

    public function test_a_picture_that_cannot_be_found_when_opening_the_form_is_not_taken_away(): void
    {
        $user = UserModel::factory()->create(['avatar_public_id' => self::OLD]);

        $this->open($user)->fillForm(['display_name' => 'Ana'])->call('save')->assertHasNoFormErrors();

        $this->assertSame(self::OLD, $user->refresh()->avatar_public_id);
    }

    public function test_one_chosen_in_the_form_replaces_whatever_the_account_has(): void
    {
        $user = $this->accountWith(self::OLD);
        $page = $this->open($user);
        $this->changesTo(self::NEW, $user);

        $page->fillForm(['avatar_public_id' => [$this->jpeg()]])->call('save')->assertHasNoFormErrors();

        $kept = (string) $user->refresh()->avatar_public_id;
        $this->assertNotContains($kept, [self::OLD, self::NEW]);
        $this->assertPicture($kept, $user);
    }

    public function test_taking_it_away_in_the_form_still_works(): void
    {
        $user = $this->accountWith(self::OLD);

        $page = $this->open($user)->fillForm(['avatar_public_id' => []])->call('save')->assertHasNoFormErrors();

        $this->assertPicture(null, $user);

        // And again once it has another
        $this->changesTo(self::NEW, $user);
        $page->fillForm(['display_name' => 'Ana'])->call('save')->assertHasNoFormErrors();
        $this->assertPicture(self::NEW, $user);
    }

    public function test_taking_it_away_leaves_none_whatever_the_account_got_meanwhile(): void
    {
        $user = $this->accountWith(self::OLD);
        $page = $this->open($user);
        $this->changesTo(self::NEW, $user);

        $page->fillForm(['avatar_public_id' => []])->call('save')->assertHasNoFormErrors();

        $this->assertPicture(null, $user);
    }

    public function test_the_browser_cannot_say_which_picture_the_form_showed(): void
    {
        $page = $this->open($this->accountWith(self::OLD));

        $this->expectException(CannotUpdateLockedPropertyException::class);

        $page->set('shownPicture', self::NEW);
    }

    public function test_taking_it_away_survives_a_refused_save(): void
    {
        RoleModel::query()->firstOrCreate(['name' => 'admin'], ['display_name' => 'Administrator']);
        $this->actingAs($this->editorWithPermissions(['users.view_any', 'users.view', 'users.update', 'users.assign_roles']));
        $user = $this->accountWith(self::OLD);

        $page = $this->open($user)->fillForm(['avatar_public_id' => [], 'roles' => ['member', 'admin']])->call('save');
        $this->assertPicture(self::OLD, $user);

        $page->fillForm(['roles' => ['member']])->call('save')->assertHasNoFormErrors();
        $this->assertPicture(null, $user);
    }

    private function accountWith(?string $picture): UserModel
    {
        if ($picture !== null) {
            $this->images->put($picture, 'image');
        }

        $user = UserModel::factory()->create(['avatar_public_id' => $picture]);
        app(MemberRoleServiceInterface::class)->assignTo($user);

        return $user;
    }

    /**
     * @return Testable<Component>
     */
    private function open(UserModel $user): Testable
    {
        return Livewire::test(EditUser::class, ['record' => $user->getRouteKey()]);
    }

    /**
     * From the profile, say, with the form still open.
     */
    private function changesTo(string $picture, UserModel $user): void
    {
        $this->images->put($picture, 'image');
        UserModel::query()->findOrFail($user->id)->update(['avatar_public_id' => $picture]);
    }

    private function jpeg(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('avatar.jpg', ImageFixtures::jpeg());
    }

    private function assertPicture(?string $picture, UserModel $user): void
    {
        $this->assertSame($picture, $user->refresh()->avatar_public_id);
        $this->assertSame($picture === null ? [] : [$picture], array_values(array_filter(
            $this->images->allFiles(),
            static fn (string $path): bool => ! str_starts_with($path, 'livewire-tmp/'),
        )));
    }
}
