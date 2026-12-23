<?php

declare(strict_types=1);

namespace Tests\Feature\Media;

use App\Application\Media\Services\UploadedImageCheckInterface;
use App\Application\Services\ImageOptimizationServiceInterface;
use App\Domain\Media\Exceptions\UploadedImageRefusedException;
use App\Filament\Forms\RichEditor\EditorImages;
use App\Filament\Resources\ArticleResource\Pages\CreateArticle;
use App\Http\Rules\AcceptedImageFormat;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserProfileModel;
use App\Infrastructure\Storage\Cloudinary\CloudinaryPathMapper;
use App\Infrastructure\Storage\Cloudinary\CloudinaryStorageAdapter;
use Cloudinary\Api\Upload\UploadApi;
use Cloudinary\Cloudinary;
use Filament\Forms\Components\RichEditor;
use Filament\Schemas\Contracts\HasSchemas;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use League\Flysystem\Filesystem;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Filament\ImageUploadFixturePage;
use Tests\Support\Images\MetadataImageFixtures;
use Tests\TestCase;

/**
 * Core#1096: an image the site cannot store is refused with a message on its own field, whether the field's
 * check says it before saving or only storing it does, and nothing is uploaded.
 */
final class RefusedImageUploadTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string UNREADABLE = 'No se ha podido leer esta imagen. Ábrela, guárdala de nuevo y vuelve a subirla.';

    private const string TOO_LARGE = 'Esta imagen tiene demasiada resolución (el máximo es de 64 megapíxeles). Redúcela y vuelve a subirla.';

    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['images.optimization.enabled' => true]);
        $this->cloudinaryDiskThatTakesNothing();
    }

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $path) {
            @unlink($path);
        }

        parent::tearDown();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function refused(): array
    {
        $jpeg = MetadataImageFixtures::jpeg();

        return [
            'a header without a picture' => [substr($jpeg, 0, (int) strpos($jpeg, "\xFF\xDA"))."\xFF\xD9", self::UNREADABLE],
            'too many pixels' => [MetadataImageFixtures::jpegClaiming(10000, 6500), self::TOO_LARGE],
        ];
    }

    #[DataProvider('refused')]
    public function test_the_rule_says_why(string $contents, string $message): void
    {
        foreach ([false, true] as $onlyImages) {
            $validator = Validator::make(['photo' => $this->upload($contents)], ['photo' => [new AcceptedImageFormat(onlyImages: $onlyImages)]]);

            $this->assertSame([$message], $validator->errors()->get('photo'));
        }
    }

    public function test_the_rule_takes_an_ordinary_photo(): void
    {
        $this->assertTrue(Validator::make(
            ['photo' => $this->upload(MetadataImageFixtures::jpeg(orientation: 6))],
            ['photo' => [new AcceptedImageFormat]],
        )->passes());
    }

    #[DataProvider('refused')]
    public function test_a_panel_field_says_it_before_saving(string $contents, string $message): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());

        Livewire::test(ImageUploadFixturePage::class)
            ->fillForm(['photo' => [UploadedFile::fake()->createWithContent('foto.jpg', $contents)]])
            ->call('save')
            ->assertHasFormErrors(['photo'])
            ->assertSee($message)
            ->assertSet('saved', null);
    }

    #[DataProvider('refused')]
    public function test_a_panel_field_says_it_when_only_storing_the_image_finds_out(string $contents, string $message): void
    {
        $this->checkThatFindsNothing();
        $this->actingAs(UserModel::factory()->admin()->create());

        Livewire::test(ImageUploadFixturePage::class)
            ->fillForm(['photo' => [UploadedFile::fake()->createWithContent('foto.jpg', $contents)]])
            ->call('save')
            ->assertHasFormErrors(['photo'])
            ->assertSee($message)
            ->assertSet('saved', null);
    }

    #[DataProvider('refused')]
    public function test_the_panel_editor_says_it_on_its_field(string $contents, string $message): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        $page = Livewire::test(CreateArticle::class)->instance();
        $this->assertInstanceOf(HasSchemas::class, $page);
        $editor = $page->getSchema('form')?->getFlatFields(withHidden: true)['content'] ?? null;
        $this->assertInstanceOf(RichEditor::class, $editor);
        $file = UploadedFile::fake()->createWithContent('foto.jpg', $contents);
        Storage::fake('tmp-for-tests')->putFileAs('livewire-tmp', $file, 'foto.jpg');

        try {
            $editor->saveUploadedFileAttachment(new TemporaryUploadedFile('foto.jpg', 'tmp-for-tests'));
            $this->fail('The image should have been refused.');
        } catch (ValidationException $e) {
            $this->assertSame(['data.content' => [$message]], $e->errors());
        }
    }

    #[DataProvider('refused')]
    public function test_the_profile_says_it_on_the_picture(string $contents, string $message): void
    {
        $user = UserModel::factory()->create();

        $this->actingAs($user)->post(route('profile.update'), ['avatar' => $this->upload($contents)])->assertSessionHasErrors(['avatar' => $message]);
        $this->checkThatFindsNothing();
        $this->actingAs($user)->post(route('profile.update'), ['avatar' => $this->upload($contents)])->assertSessionHasErrors(['avatar' => $message]);

        $this->assertNull($user->refresh()->avatar_public_id);
    }

    #[DataProvider('refused')]
    public function test_the_profile_banner_says_it(string $contents, string $message): void
    {
        $user = UserModel::factory()->create(['display_name' => 'Ana Pérez']);
        $url = route('profiles.banner.store', ['handle' => (string) UserProfileModel::query()->where('user_id', $user->id)->value('handle')]);

        $this->actingAs($user)->postJson($url, ['banner' => $this->upload($contents)])->assertJsonValidationErrors(['banner' => $message]);
        $this->checkThatFindsNothing();
        $this->actingAs($user)->postJson($url, ['banner' => $this->upload($contents)])->assertJsonValidationErrors(['banner' => $message]);
    }

    #[DataProvider('refused')]
    public function test_the_web_editor_says_it(string $contents, string $message): void
    {
        $this->checkThatFindsNothing();

        $this->actingAs(UserModel::factory()->admin()->create())
            ->postJson('/editor/imagenes/articulos', ['image' => $this->upload($contents)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['image' => $message]);
    }

    public function test_outside_a_form_the_refusal_is_reported_as_it_is(): void
    {
        $this->withoutExceptionHandling();
        $this->expectException(UploadedImageRefusedException::class);

        Storage::disk('images')->put('events/2026/12/photo.jpg', "\xFF\xD8\xFF\xD9");
    }

    public function test_a_refusal_without_an_uploaded_file_stays_a_server_error(): void
    {
        $handler = $this->app->make(ExceptionHandler::class);

        $this->assertSame(500, $handler->render(request(), UploadedImageRefusedException::unreadable())->getStatusCode());
    }

    private function checkThatFindsNothing(): void
    {
        $this->app->instance(UploadedImageCheckInterface::class, new class implements UploadedImageCheckInterface
        {
            public function check(string $contents): void {}
        });
    }

    /**
     * The real disk of the images, over a Cloudinary that fails the test if anything is uploaded.
     */
    private function cloudinaryDiskThatTakesNothing(): void
    {
        $upload = $this->createMock(UploadApi::class);
        $upload->expects($this->never())->method('upload');
        $cloudinary = $this->createStub(Cloudinary::class);
        $cloudinary->method('uploadApi')->willReturn($upload);
        $adapter = new CloudinaryStorageAdapter($cloudinary, new CloudinaryPathMapper('test'), $this->app->make(ImageOptimizationServiceInterface::class));

        Storage::set(EditorImages::DISK, new FilesystemAdapter(new Filesystem($adapter), $adapter, []));
    }

    private function upload(string $contents): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'refused-image');
        file_put_contents($path, $contents);
        $this->temporaryFiles[] = $path;

        return new UploadedFile($path, 'foto.jpg', 'image/jpeg', null, true);
    }
}
