<?php

declare(strict_types=1);

namespace Tests\Feature\Media;

use App\Application\Content\Services\EditorImageUploadAuthorizerInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Content\Enums\EditorImageOrigin;
use App\Domain\Media\UploadedImageFormats;
use App\Filament\Pages\SiteSettings;
use App\Filament\Resources\EventResource\Pages\CreateEvent;
use App\Filament\Resources\EventResource\Pages\EditEvent;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserProfileModel;
use Filament\Forms\Components\FileUpload;
use Filament\Schemas\Contracts\HasSchemas;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Js;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Filament\ImageUploadFixturePage;
use Tests\Support\Images\ImageFixtures;
use Tests\TestCase;

/**
 * core#968: an image keeps its location unless the site can take its metadata away (core#962), so
 * only JPEG, PNG and WebP are taken, plus GIF, SVG and ICO where they were taken before. The type is
 * read from the bytes: a HEIC photo named «foto.jpg» and sent as image/jpeg is still refused, with a
 * message that says which formats are taken.
 */
final class UploadedImageFormatsTest extends TestCase
{
    use LazilyRefreshDatabase;

    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('images');
        Notification::fake();
    }

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $path) {
            @unlink($path);
        }

        parent::tearDown();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function formatsTheSiteCannotClean(): array
    {
        return [
            'HEIC' => [ImageFixtures::heic()],
            'HEIF' => [ImageFixtures::heif()],
            'AVIF' => [ImageFixtures::avif()],
            'TIFF' => [ImageFixtures::tiff()],
            'BMP' => [ImageFixtures::bmp()],
        ];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function photos(): array
    {
        return [
            'JPEG' => [ImageFixtures::jpeg(), 'foto.jpg'],
            'PNG' => [ImageFixtures::png(), 'foto.png'],
            'WebP' => [ImageFixtures::webp(), 'foto.webp'],
        ];
    }

    #[DataProvider('formatsTheSiteCannotClean')]
    public function test_the_profile_refuses_an_avatar_the_site_cannot_clean_whatever_its_name(string $contents): void
    {
        $user = UserModel::factory()->create();

        $this->actingAs($user)
            ->post(route('profile.update'), ['avatar' => $this->upload($contents, 'avatar.jpg', 'image/jpeg')])
            ->assertSessionHasErrors(['avatar' => $this->message('JPEG, PNG, WebP, GIF')]);

        $this->assertNull($user->refresh()->avatar_public_id);
        $this->assertSame([], Storage::disk('images')->allFiles());
    }

    #[DataProvider('photos')]
    public function test_the_profile_takes_a_jpeg_png_or_webp_avatar(string $contents, string $name): void
    {
        $user = UserModel::factory()->create();

        $this->actingAs($user)
            ->post(route('profile.update'), ['avatar' => $this->upload($contents, $name)])
            ->assertSessionHasNoErrors();

        $this->assertNotNull($user->refresh()->avatar_public_id);
    }

    public function test_the_profile_still_takes_a_gif_avatar_and_never_an_svg(): void
    {
        $user = UserModel::factory()->create();

        $this->actingAs($user)
            ->post(route('profile.update'), ['avatar' => $this->upload(ImageFixtures::gif(1), 'avatar.gif')])
            ->assertSessionHasNoErrors();

        $this->actingAs($user)
            ->post(route('profile.update'), ['avatar' => $this->upload(ImageFixtures::svg(), 'avatar.png', 'image/png')])
            ->assertSessionHasErrors('avatar');
    }

    #[DataProvider('formatsTheSiteCannotClean')]
    public function test_the_profile_banner_refuses_a_format_the_site_cannot_clean(string $contents): void
    {
        $user = UserModel::factory()->create(['display_name' => 'Ana Pérez']);
        $handle = (string) UserProfileModel::query()->where('user_id', $user->id)->value('handle');

        $this->actingAs($user)
            ->postJson(route('profiles.banner.store', ['handle' => $handle]), ['banner' => $this->upload($contents, 'banner.jpg', 'image/jpeg')])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['banner' => __('profiles.editor.errors.banner_type')]);

        $this->assertSame([], Storage::disk('images')->allFiles());
    }

    #[DataProvider('formatsTheSiteCannotClean')]
    public function test_the_web_editor_refuses_an_image_the_site_cannot_clean(string $contents): void
    {
        $this->app->instance(EditorImageUploadAuthorizerInterface::class, new class implements EditorImageUploadAuthorizerInterface
        {
            public function canUpload(UserModel $user, EditorImageOrigin $origin): bool
            {
                return true;
            }
        });

        $this->actingAs(UserModel::factory()->create())
            ->postJson('/editor/imagenes/articulos', ['image' => $this->upload($contents, 'foto.jpg', 'image/jpeg')])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['image' => $this->message('JPEG, PNG, WebP, GIF')]);

        $this->assertSame([], Storage::disk('images')->allFiles());
    }

    #[DataProvider('formatsTheSiteCannotClean')]
    public function test_a_panel_image_field_refuses_a_format_the_site_cannot_clean(string $contents): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());

        Livewire::test(CreateEvent::class)
            ->fillForm(['image_public_id' => [$this->panelUpload($contents, 'cartel.jpg')]])
            ->call('create')
            ->assertHasFormErrors(['image_public_id'])
            ->assertSee($this->message('JPEG, PNG, WebP, GIF'));
    }

    #[DataProvider('photos')]
    public function test_a_panel_image_field_takes_jpeg_png_and_webp(string $contents, string $name): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());

        Livewire::test(CreateEvent::class)
            ->fillForm(['image_public_id' => [$this->panelUpload($contents, $name)]])
            ->call('create')
            ->assertHasNoFormErrors(['image_public_id']);
    }

    public function test_a_panel_image_field_still_takes_a_gif_but_not_an_svg_or_ico(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());

        Livewire::test(CreateEvent::class)
            ->fillForm(['image_public_id' => [$this->panelUpload(ImageFixtures::gif(1), 'cartel.gif')]])
            ->call('create')
            ->assertHasNoFormErrors(['image_public_id']);

        foreach ([ImageFixtures::svg(), ImageFixtures::ico()] as $contents) {
            Livewire::test(CreateEvent::class)
                ->fillForm(['image_public_id' => [$this->panelUpload($contents, 'cartel.png')]])
                ->call('create')
                ->assertHasFormErrors(['image_public_id']);
        }
    }

    public function test_the_panel_offers_only_the_formats_it_takes(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());

        $page = Livewire::test(CreateEvent::class)->instance();
        $this->assertInstanceOf(HasSchemas::class, $page);
        $field = $page->getSchema('form')?->getFlatFields(withHidden: true)['image_public_id'] ?? null;

        $this->assertInstanceOf(FileUpload::class, $field);
        $this->assertSame(['image/jpeg', 'image/png', 'image/webp', 'image/gif'], $field->getAcceptedFileTypes());
    }

    public function test_logos_also_take_svg_and_favicons_keep_png_ico_and_svg(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());

        Livewire::test(SiteSettings::class)
            ->fillForm([
                'site_logo_light' => [$this->panelUpload(ImageFixtures::svg(), 'logo.svg')],
                'site_logo_dark' => [$this->panelUpload(ImageFixtures::gif(1), 'logo.gif')],
                // A fake «.ico» reports application/ico, which Filament's own rule refuses: the name says PNG
                // and the bytes, which decide, say ICO
                'site_favicon_light' => [$this->panelUpload(ImageFixtures::ico(), 'favicon.png')],
                'site_favicon_dark' => [$this->panelUpload(ImageFixtures::svg(), 'favicon.svg')],
            ])
            ->call('save')
            ->assertHasNoFormErrors(['site_logo_light', 'site_logo_dark', 'site_favicon_light', 'site_favicon_dark']);

        Livewire::test(SiteSettings::class)
            ->fillForm([
                'site_logo_light' => [$this->panelUpload(ImageFixtures::ico(), 'logo.png')],
                'site_logo_email' => [$this->panelUpload(ImageFixtures::heic(), 'logo.jpg')],
                'site_favicon_light' => [$this->panelUpload(ImageFixtures::jpeg(), 'favicon.png')],
                'site_favicon_dark' => [$this->panelUpload(ImageFixtures::avif(), 'favicon.png')],
            ])
            ->call('save')
            ->assertHasFormErrors(['site_logo_light', 'site_logo_email', 'site_favicon_light', 'site_favicon_dark'])
            ->assertSee($this->message('JPEG, PNG, WebP, GIF, SVG'))
            ->assertSee($this->message('PNG, ICO, SVG'));
    }

    #[DataProvider('formatsTheSiteCannotClean')]
    public function test_a_module_field_with_filaments_own_image_rule_refuses_them_too(string $contents): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());

        Livewire::test(ImageUploadFixturePage::class)
            ->fillForm(['photo' => [$this->panelUpload($contents, 'foto.jpg')]])
            ->call('save')
            ->assertHasFormErrors(['photo'])
            ->assertSee($this->message('JPEG, PNG, WebP, GIF'))
            ->assertSet('saved', null);
    }

    public function test_a_module_field_with_filaments_own_image_rule_takes_photos_and_gif(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());

        foreach ([[ImageFixtures::jpeg(), 'foto.jpg'], [ImageFixtures::webp(), 'foto.webp'], [ImageFixtures::gif(1), 'foto.gif']] as [$contents, $name]) {
            Livewire::test(ImageUploadFixturePage::class)
                ->fillForm(['photo' => [$this->panelUpload($contents, $name)]])
                ->call('save')
                ->assertHasNoFormErrors();
        }
    }

    public function test_a_field_that_is_not_an_image_field_is_left_alone(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());

        Livewire::test(ImageUploadFixturePage::class)
            ->fillForm(['document' => [$this->panelUpload(ImageFixtures::tiff(), 'plano.tif')]])
            ->call('save')
            ->assertHasNoFormErrors();
    }

    /**
     * A panel upload: Livewire only takes fake files, which report the type of their name, so a HEIC
     * named «cartel.jpg» claims to be a JPEG, as a forged request would.
     */
    private function panelUpload(string $contents, string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $contents);
    }

    public function test_a_module_field_with_its_own_list_keeps_it_within_what_the_site_cleans(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());

        Livewire::test(ImageUploadFixturePage::class)
            ->fillForm(['logo' => [$this->panelUpload(ImageFixtures::svg(), 'logo.svg')]])
            ->call('save')
            ->assertHasNoFormErrors();

        Livewire::test(ImageUploadFixturePage::class)
            ->fillForm(['logo' => [$this->panelUpload(ImageFixtures::heic(), 'logo.png')]])
            ->call('save')
            ->assertHasFormErrors(['logo'])
            ->assertSee($this->message('PNG, SVG'));
    }

    public function test_a_module_field_with_its_own_list_names_that_list_whatever_rule_refuses(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());

        // Not an image: only Filament's own rule refuses it, with the message image() set before the list
        Livewire::test(ImageUploadFixturePage::class)
            ->fillForm(['logo' => [$this->panelUpload('%PDF-1.4', 'logo.pdf')]])
            ->call('save')
            ->assertHasFormErrors(['logo'])
            ->assertSee($this->message('PNG, SVG'))
            ->assertDontSee($this->message('JPEG, PNG, WebP, GIF'));
    }

    public function test_xml_that_only_holds_an_svg_is_refused_as_a_logo(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());

        Livewire::test(ImageUploadFixturePage::class)
            ->fillForm(['logo' => [$this->panelUpload('<?xml version="1.0"?><feed><svg/></feed>', 'logo.svg')]])
            ->call('save')
            ->assertHasFormErrors(['logo']);
    }

    /**
     * iOS Safari hands the page a JPEG instead of the camera's HEIC only when the field names the types it
     * takes: the browser is told the concrete list, never `image/*` (core#968).
     */
    public function test_the_browser_is_told_the_concrete_types_never_any_image(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());

        $event = Livewire::test(CreateEvent::class)->html();
        $module = Livewire::test(ImageUploadFixturePage::class)->html();

        foreach ([$event, $module] as $html) {
            $this->assertStringContainsString('fileUploadFormComponent', $html);
            $this->assertStringNotContainsString($this->acceptedTypesScript(['image/*']), $html);
            preg_match_all('/acceptedFileTypes: [^\n]*/', $html, $accepted);
            $this->assertNotEmpty($accepted[0]);

            foreach ($accepted[0] as $line) {
                $this->assertStringNotContainsString('heic', $line);
            }
        }

        $this->assertStringContainsString($this->acceptedTypesScript(UploadedImageFormats::IMAGES), $event);
        $this->assertStringContainsString($this->acceptedTypesScript(UploadedImageFormats::IMAGES), $module);
        $this->assertStringContainsString($this->acceptedTypesScript(['image/png', 'image/svg+xml']), $module);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function imagesStoredBefore(): array
    {
        return [
            // An SVG taken as an event image before core#968
            'SVG' => ['events/2026/11/cartel.svg', ImageFixtures::svg()],
            // The AVIF already in the library stays where it is used
            'AVIF' => ['events/2026/11/cartel.avif', ImageFixtures::avif()],
        ];
    }

    #[DataProvider('imagesStoredBefore')]
    public function test_an_image_already_stored_is_not_checked_again_when_the_form_is_saved(string $path, string $contents): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        Storage::disk('images')->put($path, $contents);
        $event = EventModel::factory()->create(['image_public_id' => $path]);

        Livewire::test(EditEvent::class, ['record' => $event->getRouteKey()])
            ->assertSet('data.image_public_id', fn (mixed $state): bool => in_array($path, (array) $state, true))
            ->call('save')
            ->assertHasNoFormErrors(['image_public_id']);

        Storage::disk('images')->assertExists($path);
    }

    #[DataProvider('imagesStoredBefore')]
    public function test_a_logo_already_stored_is_not_checked_again_when_the_settings_are_saved(string $path, string $contents): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        $path = str_replace('events/2026/11/cartel', 'branding/logo-light', $path);
        Storage::disk('images')->put($path, $contents);
        resolve(SettingsServiceInterface::class)->set('site_logo_light', $path);

        Livewire::test(SiteSettings::class)
            ->call('save')
            ->assertHasNoFormErrors(['site_logo_light']);

        $this->assertSame($path, resolve(SettingsServiceInterface::class)->get('site_logo_light'));
    }

    /**
     * The production path: an upload's type comes from its bytes, so Filament's own rule for the field's
     * list (`mimetypes`) refuses a HEIC named as one, and says the same as the core's own message.
     */
    public function test_filaments_own_rule_says_which_formats_the_field_takes(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());

        Livewire::test(CreateEvent::class)
            ->fillForm(['image_public_id' => [$this->panelUpload(ImageFixtures::heic(), 'cartel.heic')]])
            ->call('create')
            ->assertHasFormErrors(['image_public_id'])
            ->assertSee($this->message('JPEG, PNG, WebP, GIF'))
            ->assertDontSee(__('validation.mimetypes', ['attribute' => 'imagen', 'values' => 'image/jpeg, image/png, image/webp, image/gif']));

        Livewire::test(ImageUploadFixturePage::class)
            ->fillForm(['photo' => [$this->panelUpload(ImageFixtures::heic(), 'foto.heic')]])
            ->call('save')
            ->assertHasFormErrors(['photo'])
            ->assertSee($this->message('JPEG, PNG, WebP, GIF'));

        // A file that is not an image is left to Filament's rule alone, which says the same
        Livewire::test(CreateEvent::class)
            ->fillForm(['image_public_id' => [$this->panelUpload('%PDF-1.4', 'cartel.pdf')]])
            ->call('create')
            ->assertHasFormErrors(['image_public_id'])
            ->assertSee($this->message('JPEG, PNG, WebP, GIF'));
    }

    /**
     * How Filament writes a field's accepted types into the page.
     *
     * @param  list<string>  $types
     */
    private function acceptedTypesScript(array $types): string
    {
        return 'acceptedFileTypes: '.Js::from($types)->toHtml();
    }

    /**
     * A real file whose type is read from its bytes; the name and the type the browser claims are
     * whatever the test says (a fake upload would report the type of its name).
     */
    private function upload(string $contents, string $name, ?string $claimedType = null): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'image-format');
        file_put_contents($path, $contents);
        $this->temporaryFiles[] = $path;

        return new UploadedFile($path, $name, $claimedType, null, true);
    }

    private function message(string $formats): string
    {
        return __('validation.image_format', ['formats' => $formats]);
    }
}
