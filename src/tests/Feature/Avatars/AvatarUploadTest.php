<?php

declare(strict_types=1);

namespace Tests\Feature\Avatars;

use App\Application\Media\Services\MediaFileIdResolverInterface;
use App\Application\Media\Services\MediaSourceRegistryInterface;
use App\Application\Services\AuthServiceInterface;
use App\Domain\Media\ValueObjects\MediaFileId;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Infrastructure\Media\Sources\AvatarMediaSource;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use finfo;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Images\ImageFixtures;
use Tests\TestCase;

/**
 * Avatars uploaded from the profile or the admin panel are stored with the extension of
 * their bytes; animated ones keep every frame and are marked "-animated" in their name,
 * which is all the frontend has to ask for animated delivery.
 */
final class AvatarUploadTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('images');
        Notification::fake();
        config(['images.optimization.enabled' => true]);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function animatedAvatars(): array
    {
        return [
            'GIF' => [ImageFixtures::gif(2), 'avatar.gif', 'gif'],
            'GIF without loop block' => [ImageFixtures::gif(2, loop: false), 'avatar.gif', 'gif'],
            'GIF sent with a .jpg name' => [ImageFixtures::gif(2), 'avatar.jpg', 'gif'],
            'APNG' => [ImageFixtures::png(2), 'avatar.png', 'png'],
            'WebP' => [ImageFixtures::webp(2), 'avatar.webp', 'webp'],
        ];
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function staticAvatars(): array
    {
        return [
            'JPEG' => [ImageFixtures::jpeg(), 'avatar.jpg', 'jpg'],
            'PNG' => [ImageFixtures::png(), 'avatar.png', 'png'],
            // Re-encoded as the type the upload claims: the name follows the stored bytes
            'PNG sent with a .jpg name' => [ImageFixtures::png(), 'avatar.jpg', 'jpg'],
            'GIF with one frame' => [ImageFixtures::gif(1), 'avatar.gif', 'gif'],
        ];
    }

    #[DataProvider('animatedAvatars')]
    public function test_an_animated_avatar_uploaded_from_the_profile_keeps_its_frames_and_is_marked(string $contents, string $fileName, string $extension): void
    {
        $user = UserModel::factory()->create();

        $this->actingAs($user)->post(route('profile.update'), [
            'name' => $user->name,
            'display_name' => $user->display_name,
            'email' => $user->email,
            'avatar' => UploadedFile::fake()->createWithContent($fileName, $contents),
        ])->assertSessionHasNoErrors();

        $path = (string) $user->refresh()->avatar_public_id;
        $this->assertMatchesRegularExpression('#^avatars/\d{4}/\d{2}/'.self::UUID.'-animated\.'.$extension.'$#', $path);
        $this->assertStringNotContainsString($user->id, $path);
        $this->assertSame($contents, Storage::disk('images')->get($path));
    }

    #[DataProvider('staticAvatars')]
    public function test_a_static_avatar_uploaded_from_the_profile_gets_the_extension_of_its_bytes(string $contents, string $fileName, string $extension): void
    {
        $user = UserModel::factory()->create();

        $this->actingAs($user)->post(route('profile.update'), [
            'name' => $user->name,
            'display_name' => $user->display_name,
            'email' => $user->email,
            'avatar' => UploadedFile::fake()->createWithContent($fileName, $contents),
        ])->assertSessionHasNoErrors();

        $path = (string) $user->refresh()->avatar_public_id;
        $this->assertMatchesRegularExpression('#^avatars/\d{4}/\d{2}/'.self::UUID.'\.'.$extension.'$#', $path);
        $this->assertStringNotContainsString($user->id, $path);
        $this->assertStoredAs($extension, $path);
    }

    public function test_the_library_claims_and_hides_a_picture_uploaded_from_the_profile(): void
    {
        $user = UserModel::factory()->create();
        $path = app(AuthServiceInterface::class)->uploadAvatar($user->id, ImageFixtures::jpeg(), 'image/jpeg');

        $file = app(MediaFileIdResolverInterface::class)->fromStoredPath((string) $path);
        $this->assertInstanceOf(MediaFileId::class, $file);
        $source = app(MediaSourceRegistryInterface::class)->claimingSource($file);
        $this->assertInstanceOf(AvatarMediaSource::class, $source);
        $this->assertTrue($source->hidden());
    }

    public function test_replacing_a_picture_still_under_the_account_folder_deletes_it(): void
    {
        $user = UserModel::factory()->create();
        $old = 'users/'.$user->id.'/0d1c2b3a.jpg';
        Storage::disk('images')->put($old, ImageFixtures::jpeg());
        $user->update(['avatar_public_id' => $old]);

        $this->actingAs($user)->post(route('profile.update'), [
            'avatar' => UploadedFile::fake()->createWithContent('avatar.jpg', ImageFixtures::jpeg()),
            'name' => $user->name,
            'display_name' => $user->display_name,
            'email' => $user->email,
        ])->assertSessionHasNoErrors();

        Storage::disk('images')->assertMissing($old);
        Storage::disk('images')->assertExists((string) $user->refresh()->avatar_public_id);
    }

    public function test_deleting_the_account_deletes_a_picture_uploaded_from_the_profile(): void
    {
        $user = UserModel::factory()->create();
        $service = app(AuthServiceInterface::class);
        $path = (string) $service->uploadAvatar($user->id, ImageFixtures::jpeg(), 'image/jpeg');
        $service->updateAvatar($user->id, $path);
        Storage::disk('images')->assertExists($path);

        $user->refresh()->forceDelete();

        Storage::disk('images')->assertMissing($path);
    }

    #[DataProvider('animatedAvatars')]
    public function test_an_animated_avatar_uploaded_from_the_panel_keeps_its_frames_and_is_marked(string $contents, string $fileName, string $extension): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        $user = UserModel::factory()->create();

        Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
            ->fillForm(['avatar_public_id' => UploadedFile::fake()->createWithContent($fileName, $contents)])
            ->call('save')
            ->assertHasNoFormErrors();

        $path = (string) $user->refresh()->avatar_public_id;
        $this->assertMatchesRegularExpression('#^avatars/\d{4}/\d{2}/'.self::UUID.'-animated\.'.$extension.'$#', $path);
        $this->assertSame($contents, Storage::disk('images')->get($path));
    }

    #[DataProvider('staticAvatars')]
    public function test_a_static_avatar_uploaded_from_the_panel_gets_the_extension_of_its_bytes(string $contents, string $fileName, string $extension): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        $user = UserModel::factory()->create();

        Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
            ->fillForm(['avatar_public_id' => UploadedFile::fake()->createWithContent($fileName, $contents)])
            ->call('save')
            ->assertHasNoFormErrors();

        $path = (string) $user->refresh()->avatar_public_id;
        $this->assertMatchesRegularExpression('#^avatars/\d{4}/\d{2}/'.self::UUID.'\.'.$extension.'$#', $path);
        $this->assertStoredAs($extension, $path);
    }

    private function assertStoredAs(string $extension, string $path): void
    {
        $mimeType = (new finfo(FILEINFO_MIME_TYPE))->buffer((string) Storage::disk('images')->get($path));
        $this->assertSame($extension, ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif'][$mimeType] ?? $mimeType);
    }
}
