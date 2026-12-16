<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Domain\Media\UploadedImageFormats;
use App\Filament\Forms\ImageUploads;
use Filament\Forms\Components\FileUpload;
use RuntimeException;
use Tests\TestCase;

/**
 * core#968: ImageUploads sets a field's formats and message without disturbing what the field already
 * says, whatever order it is called in.
 */
final class ImageUploadsTest extends TestCase
{
    public function test_messages_already_set_are_kept_and_never_evaluated_while_the_field_is_built(): void
    {
        // MediaLibraryPicker::attachTo() sets a message that is a closure: it may only run when validating
        $tampered = static fn (): string => throw new RuntimeException('Evaluated while building the field');

        $field = FileUpload::make('image')
            ->validationMessages(['tampered' => $tampered])
            ->tap(ImageUploads::images(...));

        $messages = (fn (): array => $this->validationMessages)->call($field);

        $this->assertSame($tampered, $messages['tampered'] ?? null);
        // Its own message is read when validating too, with the field's list at that moment
        $this->assertSame(__('validation.image_format', ['formats' => 'JPEG, PNG, WebP, GIF']), $field->evaluate($messages['mimetypes'] ?? null));
        $field->acceptedFileTypes(['image/png', 'image/svg+xml']);
        $this->assertSame(__('validation.image_format', ['formats' => 'PNG, SVG']), $field->evaluate($messages['mimetypes'] ?? null));
    }

    /**
     * Built without the container, a FileUpload is Filament's own, whose avatar() asks for any image again:
     * the formats only hold when set after it, which is why core fields set them last.
     */
    public function test_avatar_asks_for_any_image_so_the_formats_go_after_it(): void
    {
        $this->assertSame(['image/*'], (new FileUpload('avatar'))->tap(ImageUploads::images(...))->avatar()->getAcceptedFileTypes());
        $this->assertSame(UploadedImageFormats::IMAGES, (new FileUpload('avatar'))->avatar()->tap(ImageUploads::images(...))->getAcceptedFileTypes());
    }

    public function test_under_the_cores_binding_avatar_names_the_concrete_formats_anyway(): void
    {
        $this->assertSame(UploadedImageFormats::IMAGES, FileUpload::make('avatar')->avatar()->getAcceptedFileTypes());
    }

    public function test_a_fields_own_list_is_kept_within_what_the_site_cleans(): void
    {
        $this->assertSame(UploadedImageFormats::IMAGES, ImageUploads::formatsOf(FileUpload::make('a')->acceptedFileTypes(['image/*'])));
        $this->assertSame(['image/png', 'image/svg+xml'], ImageUploads::formatsOf(FileUpload::make('b')->acceptedFileTypes(['image/png', 'image/heic', 'image/svg+xml'])));
        $this->assertSame(['image/jpeg'], ImageUploads::formatsOf(FileUpload::make('c')->acceptedFileTypes(['image/jpeg', 'application/pdf'])));
        $this->assertNull(ImageUploads::formatsOf(FileUpload::make('d')->acceptedFileTypes(['application/pdf'])));
        $this->assertNull(ImageUploads::formatsOf(FileUpload::make('e')));
    }
}
