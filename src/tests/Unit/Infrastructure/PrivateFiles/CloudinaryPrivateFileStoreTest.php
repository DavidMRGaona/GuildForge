<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\PrivateFiles;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Media\Contracts\MediaUsageSourceInterface;
use App\Application\Media\Services\MediaSourceRegistryInterface;
use App\Domain\Media\Enums\MediaDeliveryType;
use App\Domain\Media\ValueObjects\MediaFileId;
use App\Domain\PrivateFiles\Exceptions\PrivateFileRefusedException;
use App\Domain\PrivateFiles\Exceptions\PrivateFileUnavailableException;
use App\Domain\PrivateFiles\PrivateFileKind;
use App\Domain\PrivateFiles\PrivateFileRefusal;
use App\Domain\PrivateFiles\PrivateFileRules;
use App\Infrastructure\Images\AnimatedImageDetector;
use App\Infrastructure\Media\Jobs\ReleaseMediaFileJob;
use App\Infrastructure\Media\Services\CloudinaryMediaFileIdResolver;
use App\Infrastructure\PrivateFiles\CloudinaryPrivateFileStore;
use App\Infrastructure\PrivateFiles\PrivateFileKindDetector;
use App\Infrastructure\PrivateFiles\PrivateImageCleaner;
use App\Infrastructure\PrivateFiles\PrivateUploadCopies;
use Closure;
use Cloudinary\Api\ApiResponse;
use Cloudinary\Api\Upload\UploadApi;
use Cloudinary\Cloudinary;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Support\Images\MetadataImageFixtures;
use Tests\Support\Media\FakeMediaSource;
use Tests\Support\PrivateFiles\CloudinaryRawUploads;
use Tests\Support\PrivateFiles\FaultyUpload;
use Tests\Support\PrivateFiles\PrivateCopiesFolder;
use Tests\Support\PrivateFiles\PrivateFileFixtures;
use Tests\TestCase;

final class CloudinaryPrivateFileStoreTest extends TestCase
{
    use PrivateCopiesFolder;
    use PrivateFileFixtures;

    private const string FOLDER = 'transparency/documents/';

    private const string DOWNLOAD_URL = 'https://api.cloudinary.com/v1_1/test-cloud/raw/download?signature=secret';

    protected function tearDown(): void
    {
        $this->removePrivateFileFixtures();
        $this->removePrivateCopiesFolder();

        parent::tearDown();
    }

    public function test_a_file_is_uploaded_as_a_private_raw_resource_with_a_random_id_under_the_prefix(): void
    {
        $cloudinary = new CloudinaryRawUploads;
        $path = $this->pdfFixture();

        $stored = $this->store(upload: $cloudinary)->store($path, self::FOLDER, [PrivateFileKind::Pdf], 1024 * 1024);

        $this->assertMatchesRegularExpression('#\Atransparency/documents/[0-9a-f-]{36}\z#', $stored->path);
        $this->assertTrue(PrivateFileRules::isPath($stored->path));
        $this->assertSame(PrivateFileKind::Pdf, $stored->kind);
        $this->assertSame(filesize($path), $stored->bytes);
        $this->assertCount(1, $cloudinary->uploads);
        ['fields' => $fields, 'contents' => $contents] = $cloudinary->uploads[0];
        $this->assertStringEqualsFile($path, $contents);
        $this->assertSame('guildforge/'.$stored->path, $fields['public_id']);
        $this->assertSame('private', $fields['type']);
        $this->assertSame('0', $fields['overwrite']);
        $this->assertSame('guildforge/transparency/documents', $fields['asset_folder']);
        $this->assertArrayNotHasKey('filename_override', $fields);
        $this->assertSame([], $cloudinary->destroyed);
    }

    /**
     * Cloudinary refuses a raw file named `.bin` and adds any other extension to the id asked for (core#1146).
     *
     * @param  Closure(self): string  $file
     */
    #[DataProvider('namedFiles')]
    public function test_cloudinary_never_gets_a_name_with_an_extension(Closure $file, string $name, PrivateFileKind $kind): void
    {
        $cloudinary = new CloudinaryRawUploads;
        $path = $this->named($file($this), $name);

        $stored = $this->store(upload: $cloudinary)->store($path, self::FOLDER, [$kind], 1024 * 1024);

        $this->assertCount(1, $cloudinary->uploads);
        $sent = $cloudinary->uploads[0];
        $this->assertStringNotContainsString('.', (string) $sent['filename']);
        // Livewire's name carries the original one
        $this->assertStringNotContainsString('meta', (string) $sent['filename']);
        $this->assertSame('guildforge/'.$stored->path, $sent['fields']['public_id']);
        $this->assertStringEqualsFile($path, $sent['contents']);
        $this->assertSame($kind, $stored->kind);
        $this->assertSame([], $cloudinary->destroyed);
        // The uploaded file stays the caller's; the copy goes
        $this->assertCopyIsGone($cloudinary, $path);
    }

    /**
     * @return array<string, array{Closure(self): string, string, PrivateFileKind}>
     */
    public static function namedFiles(): array
    {
        $livewire = 'k3Jh8sLq0ZxV1bN5mT7rYw2cD4fG6a-meta'.base64_encode('Acta de la asamblea.pdf').'-.bin';

        return [
            'PDF as .bin' => [static fn (self $test): string => $test->pdfFixture(), 'upload.bin', PrivateFileKind::Pdf],
            'PDF as .pdf' => [static fn (self $test): string => $test->pdfFixture(), 'acta.pdf', PrivateFileKind::Pdf],
            'PDF named by Livewire' => [static fn (self $test): string => $test->pdfFixture(), $livewire, PrivateFileKind::Pdf],
            'workbook as .bin' => [static fn (self $test): string => $test->xlsxFixture(), 'upload.bin', PrivateFileKind::Xlsx],
            'OpenDocument as .ods' => [static fn (self $test): string => $test->odsFixture(), 'cuentas.2026.ods', PrivateFileKind::Ods],
            'CSV as .bin' => [static fn (self $test): string => $test->fixture("fecha,importe\n2026-01-01,10\n"), 'upload.bin', PrivateFileKind::Csv],
            'image without metadata as .png' => [static fn (self $test): string => $test->pngFixture(metadata: false), 'ticket.png', PrivateFileKind::Png],
        ];
    }

    public function test_the_copy_sent_is_readable_by_the_site_alone_and_goes_when_the_upload_fails(): void
    {
        $cloudinary = new CloudinaryRawUploads(unreachable: true);
        $path = $this->named($this->pdfFixture(), 'acta.pdf');

        try {
            $this->store(upload: $cloudinary)->store($path, self::FOLDER, [PrivateFileKind::Pdf], 1024);
            $this->fail('A failed upload must throw');
        } catch (PrivateFileUnavailableException) {
            $this->assertCopyIsGone($cloudinary, $path);
            $this->assertSame([0600], $cloudinary->localPermissions);
        }
    }

    public function test_the_copy_goes_when_the_answer_is_not_the_file_asked_for(): void
    {
        $cloudinary = new CloudinaryRawUploads(['type' => 'upload']);
        $path = $this->named($this->pdfFixture(), 'acta.pdf');

        try {
            $this->store(upload: $cloudinary)->store($path, self::FOLDER, [PrivateFileKind::Pdf], 1024);
            $this->fail('An answer for another delivery type must throw');
        } catch (PrivateFileUnavailableException) {
            $this->assertCopyIsGone($cloudinary, $path);
            $this->assertSame([$cloudinary->uploads[0]['fields']['public_id']], $cloudinary->destroyed);
        }
    }

    /**
     * Neither the application's log nor the one Cloudinary's library writes on its own, through error_log(),
     * may name the file as it was uploaded. The library logs the local path it cannot open and the errors the
     * service answers, so what it is given must be the store's copy.
     */
    #[DataProvider('failedUploads')]
    public function test_no_log_names_the_file_when_the_upload_fails(CloudinaryRawUploads $cloudinary): void
    {
        $path = $this->named($this->pdfFixture(), 'expediente-reservado.pdf');
        $logged = '';
        Log::listen(static function (MessageLogged $entry) use (&$logged): void {
            $logged .= $entry->message.' '.json_encode($entry->context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
        });
        $libraryLog = $this->fixture('');
        $errorLog = ini_set('error_log', $libraryLog);

        try {
            $this->store(upload: $cloudinary)->store($path, self::FOLDER, [PrivateFileKind::Pdf], 1024);
            $this->fail('A failed upload must throw');
        } catch (PrivateFileUnavailableException $e) {
            $this->assertStringNotContainsString('expediente', $e->getMessage());
            $this->assertNull($e->getPrevious());
        } finally {
            ini_set('error_log', (string) $errorLog);
        }

        $library = (string) file_get_contents($libraryLog);
        // Without this the checks below would pass on an empty log
        $this->assertStringContainsString('cloudinary.CRITICAL', $library);

        foreach ([$logged, $library] as $log) {
            $this->assertStringNotContainsString('expediente', $log);
            $this->assertStringNotContainsString(dirname($path), $log);
        }
    }

    /**
     * @return array<string, array{CloudinaryRawUploads}>
     */
    public static function failedUploads(): array
    {
        return [
            'the network fails' => [new CloudinaryRawUploads(unreachable: true, loggingEverything: true)],
            'the file is gone when it is sent' => [new CloudinaryRawUploads(vanishing: true, loggingEverything: true)],
            'the refusal names the file it got' => [new CloudinaryRawUploads(refusingByName: true, loggingEverything: true)],
        ];
    }

    #[DataProvider('faultyUploads')]
    public function test_a_file_that_cannot_be_copied_whole_is_never_uploaded(string $upload): void
    {
        $cloudinary = new CloudinaryRawUploads;

        try {
            $this->store(upload: $cloudinary)->store($upload, self::FOLDER, [PrivateFileKind::Pdf], 1024);
            $this->fail('A copy that is not whole must throw');
        } catch (PrivateFileUnavailableException $e) {
            $this->assertNull($e->getPrevious());
        }

        $this->assertSame([], $cloudinary->uploads);
        $this->assertSame([], $this->leftInPrivateCopiesFolder());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function faultyUploads(): array
    {
        return [
            'it cannot be opened' => [FaultyUpload::cannotBeOpened()],
            'it breaks off midway' => [FaultyUpload::breaksOffMidway()],
        ];
    }

    public function test_the_copy_is_made_in_the_folder_the_leftovers_are_pruned_from(): void
    {
        $cloudinary = new CloudinaryRawUploads;

        $this->store(upload: $cloudinary)->store($this->pdfFixture(), self::FOLDER, [PrivateFileKind::Pdf], 1024);

        $this->assertSame($this->privateCopiesFolder(), dirname($cloudinary->localFiles[0]));
        $this->assertSame([], $this->leftInPrivateCopiesFolder());
    }

    /**
     * @param  Closure(self): array{string, PrivateFileKind, int}  $rejected  the file, the kind taken and the maximum
     */
    #[DataProvider('rejectedFiles')]
    public function test_the_copy_goes_when_the_file_is_refused_after_copying_it(Closure $rejected, PrivateFileRefusal $reason): void
    {
        [$path, $kind, $maximum] = $rejected($this);
        $upload = $this->createMock(UploadApi::class);
        $upload->expects($this->never())->method('upload');

        $refusal = $this->refusal(fn () => $this->store(upload: $upload)->store($path, self::FOLDER, [$kind], $maximum));

        $this->assertSame($reason, $refusal->reason);
        $this->assertSame([], $this->leftInPrivateCopiesFolder());
        $this->assertFileExists($path);
    }

    /**
     * @return array<string, array{Closure(self): array{string, PrivateFileKind, int}, PrivateFileRefusal}>
     */
    public static function rejectedFiles(): array
    {
        return [
            'a kind not taken' => [
                static fn (self $test): array => [$test->pdfFixture(), PrivateFileKind::Csv, 1024],
                PrivateFileRefusal::KindNotAccepted,
            ],
            'a damaged image' => [
                static fn (self $test): array => [$test->fixture("\xFF\xD8\xFF\x00".str_repeat('GPS 40.25N ', 20)), PrivateFileKind::Jpeg, 1024],
                PrivateFileRefusal::UnreadableImage,
            ],
            'an image too large once upright' => [
                static function (self $test): array {
                    $photo = $test->coarsePhotoStoredTurned();

                    return [$photo, PrivateFileKind::Jpeg, (int) filesize($photo)];
                },
                PrivateFileRefusal::TooLargeOnceUpright,
            ],
        ];
    }

    public function test_what_is_sent_is_what_was_checked_even_if_the_file_changes_meanwhile(): void
    {
        $path = $this->named($this->pdfFixture(), 'acta.pdf');
        $checked = (string) file_get_contents($path);
        $cloudinary = new CloudinaryRawUploads;

        // The client is built between the check and the upload
        $stored = $this->store(upload: $cloudinary, beforeUpload: static function () use ($path): void {
            file_put_contents($path, '<html><script>alert(1)</script></html>');
        })->store($path, self::FOLDER, [PrivateFileKind::Pdf], 1024);

        $this->assertSame($checked, $cloudinary->uploads[0]['contents']);
        $this->assertSame(strlen($checked), $stored->bytes);
    }

    /**
     * @param  Closure(self): string  $photo
     */
    #[DataProvider('photos')]
    public function test_only_a_clean_upright_copy_of_a_photo_is_uploaded(Closure $photo, PrivateFileKind $kind): void
    {
        $original = $photo($this);
        $upload = $this->createMock(UploadApi::class);
        $sent = null;
        $upload->expects($this->once())->method('upload')->willReturnCallback(
            static function (string $file, array $options) use (&$sent): ApiResponse {
                $sent = [$file, (string) file_get_contents($file), $options];

                return new ApiResponse(['public_id' => $options['public_id'], 'resource_type' => 'raw', 'type' => 'private'], []);
            },
        );

        $stored = $this->store(upload: $upload)->store($original, self::FOLDER, [PrivateFileKind::Pdf, $kind], 1024 * 1024);

        $this->assertIsArray($sent);
        [$file, $contents, $options] = $sent;
        $this->assertNotSame($original, $file);
        $this->assertNoImageMetadata($contents);
        $size = getimagesizefromstring($contents);
        $this->assertIsArray($size);
        $this->assertSame([MetadataImageFixtures::HEIGHT, MetadataImageFixtures::WIDTH], [$size[0], $size[1]]);
        // Never an `image`: its transformed versions would open for anybody
        $this->assertSame('raw', $options['resource_type']);
        $this->assertSame('private', $options['type']);
        $this->assertSame($kind, $stored->kind);
        $this->assertSame(strlen($contents), $stored->bytes);
        // The copy goes and the uploaded file stays the caller's
        $this->assertFileDoesNotExist($file);
        $this->assertFileExists($original);
    }

    /**
     * @return array<string, array{Closure(self): string, PrivateFileKind}>
     */
    public static function photos(): array
    {
        return [
            'JPEG' => [static fn (self $test): string => $test->jpegFixture(orientation: 6), PrivateFileKind::Jpeg],
            'PNG' => [static fn (self $test): string => $test->pngFixture(orientation: 6), PrivateFileKind::Png],
            'WebP' => [static fn (self $test): string => $test->webpFixture(orientation: 6), PrivateFileKind::Webp],
        ];
    }

    public function test_the_clean_copy_goes_when_the_upload_fails(): void
    {
        $file = null;
        $upload = $this->createStub(UploadApi::class);
        $upload->method('upload')->willReturnCallback(static function (string $path) use (&$file): never {
            $file = $path;

            throw new RuntimeException('timeout');
        });

        try {
            $this->store(upload: $upload)->store($this->jpegFixture(), self::FOLDER, [PrivateFileKind::Jpeg], 1024 * 1024);
            $this->fail('A failed upload must throw');
        } catch (PrivateFileUnavailableException) {
            $this->assertIsString($file);
            $this->assertFileDoesNotExist($file);
        }
    }

    public function test_a_photo_that_cannot_be_cleaned_is_never_uploaded(): void
    {
        $upload = $this->createMock(UploadApi::class);
        $upload->expects($this->never())->method('upload');
        $damaged = $this->fixture("\xFF\xD8\xFF\x00".str_repeat('GPS 40.25N ', 20));

        $refusal = $this->refusal(fn () => $this->store(upload: $upload)->store($damaged, self::FOLDER, [PrivateFileKind::Jpeg], 1024));

        $this->assertSame(PrivateFileRefusal::UnreadableImage, $refusal->reason);
    }

    public function test_a_photo_within_the_maximum_that_outgrows_it_once_upright_is_never_uploaded(): void
    {
        $upload = $this->createMock(UploadApi::class);
        $upload->expects($this->never())->method('upload');
        $photo = $this->coarsePhotoStoredTurned();
        $maximum = (int) filesize($photo);

        $refusal = $this->refusal(fn () => $this->store(upload: $upload)->store($photo, self::FOLDER, [PrivateFileKind::Jpeg], $maximum));

        $this->assertSame(PrivateFileRefusal::TooLargeOnceUpright, $refusal->reason);
        $this->assertSame($maximum, $refusal->maxBytes);
    }

    #[DataProvider('animations')]
    public function test_an_animated_image_is_uploaded_with_its_frames_and_without_metadata(string $animation, PrivateFileKind $kind): void
    {
        $sent = null;
        $upload = $this->createStub(UploadApi::class);
        $upload->method('upload')->willReturnCallback(static function (string $file, array $options) use (&$sent): ApiResponse {
            $sent = (string) file_get_contents($file);

            return new ApiResponse(['public_id' => $options['public_id'], 'resource_type' => 'raw', 'type' => 'private'], []);
        });

        $this->store(upload: $upload)->store($this->fixture($animation), self::FOLDER, [$kind], 1024 * 1024);

        $this->assertIsString($sent);
        $this->assertNoImageMetadata($sent);
        $this->assertTrue((new AnimatedImageDetector)->isAnimated($sent));
    }

    /**
     * @return array<string, array{string, PrivateFileKind}>
     */
    public static function animations(): array
    {
        return [
            'PNG' => [MetadataImageFixtures::animatedPng(), PrivateFileKind::Png],
            'WebP' => [MetadataImageFixtures::animatedWebp(), PrivateFileKind::Webp],
        ];
    }

    public function test_an_image_is_refused_while_impersonating_before_it_is_read(): void
    {
        $upload = $this->createMock(UploadApi::class);
        $upload->expects($this->never())->method('upload');
        $store = $this->store(upload: $upload, impersonating: true);

        // A file nobody could read gets the same answer: the impersonation is asked about first
        foreach ([$this->jpegFixture(), '/nonexistent/photo.jpg'] as $photo) {
            $refusal = $this->refusal(fn () => $store->store($photo, self::FOLDER, [PrivateFileKind::Jpeg], 1024 * 1024));

            $this->assertSame(PrivateFileRefusal::Impersonating, $refusal->reason);
        }
    }

    public function test_a_photo_is_refused_by_a_module_that_only_takes_documents(): void
    {
        $upload = $this->createMock(UploadApi::class);
        $upload->expects($this->never())->method('upload');

        $refusal = $this->refusal(fn () => $this->store(upload: $upload)->store($this->jpegFixture(), self::FOLDER, [PrivateFileKind::Pdf, PrivateFileKind::Csv], 1024 * 1024));

        $this->assertSame(PrivateFileRefusal::KindNotAccepted, $refusal->reason);
    }

    public function test_the_permanently_signed_address_of_the_upload_answer_never_leaves_the_store(): void
    {
        $log = Log::spy();
        $answer = fn (string $type): UploadApi => $this->answering([
            'resource_type' => 'raw',
            'type' => $type,
            'bytes' => 10,
            'url' => 'http://res.cloudinary.com/test-cloud/raw/private/s--permanent--/v1/x',
            'secure_url' => 'https://res.cloudinary.com/test-cloud/raw/private/s--permanent--/v1/x',
        ]);

        // Stored: the DTO holds path, kind and size only
        $stored = $this->store(upload: $answer('private'))->store($this->pdfFixture(), self::FOLDER, [PrivateFileKind::Pdf], 1024);
        $this->assertStringNotContainsString('s--permanent--', serialize($stored));
        $this->assertSame(['path', 'kind', 'bytes'], array_keys(get_object_vars($stored)));

        // Refused answer: neither the exception nor the log carries it
        try {
            $this->store(upload: $answer('upload'))->store($this->pdfFixture(), self::FOLDER, [PrivateFileKind::Pdf], 1024);
            $this->fail('An answer for another delivery type must throw');
        } catch (PrivateFileUnavailableException $e) {
            $this->assertStringNotContainsString('s--permanent--', $e->getMessage());
            $this->assertNull($e->getPrevious());
        }

        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => ! str_contains($message.json_encode($context, JSON_THROW_ON_ERROR), 'permanent'),
        );
    }

    public function test_two_uploads_get_different_ids(): void
    {
        $store = $this->store(upload: new CloudinaryRawUploads);
        $first = $store->store($this->pdfFixture(), self::FOLDER, [PrivateFileKind::Pdf], 1024);
        $second = $store->store($this->pdfFixture(), self::FOLDER, [PrivateFileKind::Pdf], 1024);

        $this->assertNotSame($first->path, $second->path);
    }

    public function test_a_file_larger_than_the_modules_maximum_is_refused_before_anything_is_sent(): void
    {
        $upload = $this->createMock(UploadApi::class);
        $upload->expects($this->never())->method('upload');

        $refusal = $this->refusal(fn () => $this->store(upload: $upload)->store($this->pdfFixture(str_repeat('x', 400)), self::FOLDER, [PrivateFileKind::Pdf], 100));

        $this->assertSame(PrivateFileRefusal::TooLarge, $refusal->reason);
        $this->assertSame(100, $refusal->maxBytes);
    }

    public function test_a_maximum_above_the_stores_limit_is_a_programming_error(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->store()->store($this->pdfFixture(), self::FOLDER, [PrivateFileKind::Pdf], PrivateFileRules::MAX_BYTES + 1);
    }

    public function test_an_empty_list_of_kinds_is_a_programming_error(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->store()->store($this->pdfFixture(), self::FOLDER, [], 1024);
    }

    public function test_a_file_of_another_kind_is_refused_whatever_its_name(): void
    {
        $upload = $this->createMock(UploadApi::class);
        $upload->expects($this->never())->method('upload');

        $refusal = $this->refusal(fn () => $this->store(upload: $upload)->store(
            $this->xlsxFixture(mainContentType: 'application/vnd.ms-excel.sheet.macroEnabled.main+xml', name: 'cuentas.xlsx'),
            self::FOLDER,
            [PrivateFileKind::Pdf, PrivateFileKind::Xlsx],
            1024 * 1024,
        ));

        $this->assertSame(PrivateFileRefusal::KindNotAccepted, $refusal->reason);
        $this->assertSame([PrivateFileKind::Pdf, PrivateFileKind::Xlsx], $refusal->accepted);
    }

    public function test_an_empty_or_missing_file_is_unreadable(): void
    {
        $this->assertSame(PrivateFileRefusal::Unreadable, $this->refusal(fn () => $this->store()->store($this->fixture(''), self::FOLDER, [PrivateFileKind::Csv], 1024))->reason);
        $this->assertSame(PrivateFileRefusal::Unreadable, $this->refusal(fn () => $this->store()->store('/nonexistent/file', self::FOLDER, [PrivateFileKind::Csv], 1024))->reason);
    }

    public function test_a_folder_no_source_claims_is_refused(): void
    {
        $upload = $this->createMock(UploadApi::class);
        $upload->expects($this->never())->method('upload');

        $refusal = $this->refusal(fn () => $this->store(upload: $upload)->store($this->pdfFixture(), 'elsewhere/', [PrivateFileKind::Pdf], 1024));

        $this->assertSame(PrivateFileRefusal::FolderNotClaimed, $refusal->reason);
    }

    public function test_a_malformed_folder_is_refused(): void
    {
        foreach (['transparency/documents', '/transparency/', '../x/', 'Transparency/', ''] as $folder) {
            $this->assertSame(
                PrivateFileRefusal::FolderNotClaimed,
                $this->refusal(fn () => $this->store()->store($this->pdfFixture(), $folder, [PrivateFileKind::Pdf], 1024))->reason,
                $folder,
            );
        }
    }

    public function test_a_folder_of_a_hidden_source_is_refused(): void
    {
        // Like the avatars: its files are never listed, so a private file there could never be released
        $registry = $this->createStub(MediaSourceRegistryInterface::class);
        $registry->method('claimingSource')->willReturn(new FakeMediaSource('transparency.documents', [self::FOLDER], hidden: true));
        $upload = $this->createMock(UploadApi::class);
        $upload->expects($this->never())->method('upload');

        $refusal = $this->refusal(fn () => $this->store(upload: $upload, registry: $registry)->store($this->pdfFixture(), self::FOLDER, [PrivateFileKind::Pdf], 1024));

        $this->assertSame(PrivateFileRefusal::FolderNotClaimed, $refusal->reason);
    }

    public function test_an_upload_kept_as_something_else_is_undone_as_cloudinary_described_it(): void
    {
        $upload = $this->createMock(UploadApi::class);
        $upload->method('upload')->willReturnCallback(static fn (string $file, array $options): ApiResponse => new ApiResponse([
            'public_id' => $options['public_id'],
            'resource_type' => 'raw',
            'type' => 'upload',
            'secure_url' => 'https://res.cloudinary.com/test-cloud/raw/upload/v1/x',
        ], []));
        $destroyed = null;
        $upload->expects($this->once())->method('destroy')->willReturnCallback(
            static function (string $publicId, array $options) use (&$destroyed): ApiResponse {
                $destroyed = [$publicId, $options];

                return new ApiResponse(['result' => 'ok'], []);
            },
        );

        try {
            $this->store(upload: $upload)->store($this->pdfFixture(), self::FOLDER, [PrivateFileKind::Pdf], 1024);
            $this->fail('An answer for another delivery type must throw');
        } catch (PrivateFileUnavailableException) {
        }

        $this->assertIsArray($destroyed);
        $this->assertMatchesRegularExpression('#\Aguildforge/transparency/documents/[0-9a-f-]{36}\z#', $destroyed[0]);
        $this->assertSame(['resource_type' => 'raw', 'type' => 'upload', 'invalidate' => true], $destroyed[1]);
    }

    public function test_an_undo_that_fails_leaves_a_warning_without_the_address(): void
    {
        $log = Log::spy();
        $upload = $this->createStub(UploadApi::class);
        $upload->method('upload')->willReturnCallback(static fn (string $file, array $options): ApiResponse => new ApiResponse([
            'public_id' => $options['public_id'],
            'resource_type' => 'image',
            'type' => 'upload',
            'secure_url' => 'https://res.cloudinary.com/test-cloud/image/upload/v1/leaked',
        ], []));
        $upload->method('destroy')->willThrowException(new RuntimeException('https://res.cloudinary.com/test-cloud/image/upload/v1/leaked'));

        try {
            $this->store(upload: $upload)->store($this->pdfFixture(), self::FOLDER, [PrivateFileKind::Pdf], 1024);
            $this->fail('An answer for another delivery type must throw');
        } catch (PrivateFileUnavailableException) {
        }

        $log->shouldHaveReceived('warning')->withArgs(
            static fn (string $message, array $context): bool => str_contains($message, 'could not be undone')
                && str_starts_with((string) $context['path'], self::FOLDER)
                && $context['exception'] === RuntimeException::class
                && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'leaked'),
        )->once();
    }

    public function test_a_registry_that_fails_refuses_the_folder(): void
    {
        $registry = $this->createStub(MediaSourceRegistryInterface::class);
        $registry->method('claimingSource')->willThrowException(new RuntimeException('broken'));

        $refusal = $this->refusal(fn () => $this->store(registry: $registry)->store($this->pdfFixture(), self::FOLDER, [PrivateFileKind::Pdf], 1024));

        $this->assertSame(PrivateFileRefusal::FolderNotClaimed, $refusal->reason);
    }

    public function test_storing_is_refused_while_impersonating(): void
    {
        $upload = $this->createMock(UploadApi::class);
        $upload->expects($this->never())->method('upload');

        $refusal = $this->refusal(fn () => $this->store(upload: $upload, impersonating: true)->store($this->pdfFixture(), self::FOLDER, [PrivateFileKind::Pdf], 1024));

        $this->assertSame(PrivateFileRefusal::Impersonating, $refusal->reason);
    }

    public function test_storing_without_a_prefix_is_refused(): void
    {
        $refusal = $this->refusal(fn () => $this->store(prefix: '')->store($this->pdfFixture(), self::FOLDER, [PrivateFileKind::Pdf], 1024));

        $this->assertSame(PrivateFileRefusal::EmptyPrefix, $refusal->reason);
    }

    public function test_an_upload_that_fails_is_unavailable_without_its_cause(): void
    {
        $upload = $this->createStub(UploadApi::class);
        $upload->method('upload')->willThrowException(new RuntimeException('api_key=secret'));

        try {
            $this->store(upload: $upload)->store($this->pdfFixture(), self::FOLDER, [PrivateFileKind::Pdf], 1024);
            $this->fail('A failed upload must throw');
        } catch (PrivateFileUnavailableException $e) {
            $this->assertNull($e->getPrevious());
            $this->assertStringNotContainsString('secret', $e->getMessage());
        }
    }

    public function test_an_answer_that_is_not_the_private_raw_file_asked_for_is_unavailable(): void
    {
        $upload = $this->createStub(UploadApi::class);
        $upload->method('upload')->willReturnCallback(static fn (string $file, array $options): ApiResponse => new ApiResponse([
            'public_id' => $options['public_id'],
            'resource_type' => 'raw',
            'type' => 'upload',
        ], []));

        $this->expectException(PrivateFileUnavailableException::class);

        $this->store(upload: $upload)->store($this->pdfFixture(), self::FOLDER, [PrivateFileKind::Pdf], 1024);
    }

    public function test_open_reads_the_file_with_a_signed_address_that_expires_in_minutes(): void
    {
        Http::fake([self::DOWNLOAD_URL => Http::response('%PDF-1.4 bytes')]);
        $upload = $this->createMock(UploadApi::class);
        $upload->expects($this->once())->method('privateDownloadUrl')
            ->with(
                'guildforge/transparency/documents/0f8fad5b-d9cb-469f-a165-70867728950e',
                '',
                $this->callback(static fn (array $options): bool => $options['resource_type'] === 'raw'
                    && $options['type'] === 'private'
                    && $options['expires_at'] > time()
                    && $options['expires_at'] <= time() + PrivateFileRules::READ_URL_SECONDS),
            )
            ->willReturn(self::DOWNLOAD_URL);

        $stream = $this->store(upload: $upload)->open('transparency/documents/0f8fad5b-d9cb-469f-a165-70867728950e');

        $this->assertSame('%PDF-1.4 bytes', $stream->getContents());
        Http::assertSent(static fn (Request $request): bool => $request->url() === self::DOWNLOAD_URL);
    }

    public function test_open_is_allowed_while_impersonating(): void
    {
        Http::fake([self::DOWNLOAD_URL => Http::response('bytes')]);

        $stream = $this->store(upload: $this->downloading(), impersonating: true)->open('transparency/documents/0f8fad5b-d9cb-469f-a165-70867728950e');

        $this->assertSame('bytes', (string) $stream);
    }

    public function test_a_failed_download_is_logged_without_the_signed_address(): void
    {
        Http::fake([self::DOWNLOAD_URL => Http::response('', 401, ['X-Cld-Error' => 'deny or ACL failure'])]);
        $log = Log::spy();

        try {
            $this->store(upload: $this->downloading())->open('transparency/documents/0f8fad5b-d9cb-469f-a165-70867728950e');
            $this->fail('A refused download must throw');
        } catch (PrivateFileUnavailableException $e) {
            $this->assertNull($e->getPrevious());
            $this->assertStringNotContainsString('signature', $e->getMessage());
        }

        $log->shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context): bool => $context['status'] === 401
            && $context['path'] === 'transparency/documents/0f8fad5b-d9cb-469f-a165-70867728950e'
            && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'signature'))->once();
    }

    /** core#1155: one that is gone will not come back, one the store cannot give now may */
    #[TestWith([404, true])]
    #[TestWith([401, false])]
    #[TestWith([500, false])]
    public function test_a_file_the_store_does_not_have_is_told_apart(int $status, bool $missing): void
    {
        Http::fake([self::DOWNLOAD_URL => Http::response('', $status)]);

        try {
            $this->store(upload: $this->downloading())->open('transparency/documents/0f8fad5b-d9cb-469f-a165-70867728950e');
            $this->fail('A refused download must throw');
        } catch (PrivateFileUnavailableException $e) {
            $this->assertSame($missing, $e->missing);
        }
    }

    public function test_a_download_that_cannot_connect_never_carries_the_address(): void
    {
        Http::fake(static fn () => throw new RuntimeException('cURL error 28 for '.self::DOWNLOAD_URL));

        try {
            $this->store(upload: $this->downloading())->open('transparency/documents/0f8fad5b-d9cb-469f-a165-70867728950e');
            $this->fail('A failed download must throw');
        } catch (PrivateFileUnavailableException $e) {
            $this->assertNull($e->getPrevious());
            $this->assertStringNotContainsString('signature', $e->getMessage());
        }
    }

    public function test_open_refuses_a_path_the_store_never_gives(): void
    {
        foreach (['transparency/documents/report.pdf', '../secrets/0f8fad5b-d9cb-469f-a165-70867728950e', 'https://res.cloudinary.com/x'] as $path) {
            $this->assertSame(PrivateFileRefusal::InvalidPath, $this->refusal(fn () => $this->store()->open($path))->reason, $path);
        }
    }

    public function test_release_queues_the_library_check_after_the_commit_as_a_private_raw_file(): void
    {
        Bus::fake();

        $this->store()->release('transparency/documents/0f8fad5b-d9cb-469f-a165-70867728950e');

        Bus::assertDispatched(ReleaseMediaFileJob::class, static fn (ReleaseMediaFileJob $job): bool => $job->afterCommit === true
            && $job->fileId === 'transparency/documents/0f8fad5b-d9cb-469f-a165-70867728950e'
            && $job->resourceType === 'raw'
            && $job->deliveryType === MediaDeliveryType::Private->value);
    }

    public function test_release_is_refused_while_impersonating(): void
    {
        Bus::fake();

        $this->assertSame(PrivateFileRefusal::Impersonating, $this->refusal(fn () => $this->store(impersonating: true)->release('transparency/documents/0f8fad5b-d9cb-469f-a165-70867728950e'))->reason);
        Bus::assertNothingDispatched();
    }

    public function test_release_refuses_a_path_the_store_never_gives(): void
    {
        Bus::fake();

        $this->assertSame(PrivateFileRefusal::InvalidPath, $this->refusal(fn () => $this->store()->release('events/2026/11/photo.jpg'))->reason);
        Bus::assertNothingDispatched();
    }

    private function refusal(callable $call): PrivateFileRefusedException
    {
        try {
            $call();
        } catch (PrivateFileRefusedException $e) {
            return $e;
        }

        $this->fail('The store should have refused');
    }

    /**
     * A small photo that weighs more once it is turned: coarse enough for encoding it again to grow it.
     */
    private function coarsePhotoStoredTurned(): string
    {
        // Coarse enough to weigh more when it is encoded again
        $image = imagecreatetruecolor(320, 240);

        for ($x = 0; $x < 320; $x += 4) {
            imagefilledrectangle($image, $x, 0, $x + 3, 239, ($x * 7919) & 0xFFFFFF);
        }

        ob_start();
        imagejpeg($image, null, 5);

        return $this->fixture(substr_replace((string) ob_get_clean(), MetadataImageFixtures::jpegSegment(0xE1, "Exif\x00\x00".MetadataImageFixtures::exif(6)), 2, 0));
    }

    /**
     * The fixture under another name, as an upload may come.
     */
    private function named(string $fixture, string $name): string
    {
        $directory = sys_get_temp_dir().'/private-file-'.bin2hex(random_bytes(6));
        mkdir($directory);
        $path = $directory.'/'.$name;
        rename($fixture, $path);
        $this->privateFileFixturePaths[] = $path;
        $this->privateFileFixturePaths[] = $directory;

        return $path;
    }

    private function assertCopyIsGone(CloudinaryRawUploads $cloudinary, string $original): void
    {
        $this->assertCount(1, $cloudinary->localFiles);
        $this->assertNotSame($original, $cloudinary->localFiles[0]);
        $this->assertFileDoesNotExist($cloudinary->localFiles[0]);
        $this->assertFileExists($original);
    }

    /**
     * @param  array<string, mixed>  $answer  merged into an answer for the public id asked for
     */
    private function answering(array $answer): UploadApi
    {
        $upload = $this->createStub(UploadApi::class);
        $upload->method('upload')->willReturnCallback(static fn (string $file, array $options): ApiResponse => new ApiResponse([
            'public_id' => $options['public_id'],
            ...$answer,
        ], []));

        return $upload;
    }

    private function downloading(): UploadApi
    {
        $upload = $this->createStub(UploadApi::class);
        $upload->method('privateDownloadUrl')->willReturn(self::DOWNLOAD_URL);

        return $upload;
    }

    private function store(
        ?UploadApi $upload = null,
        bool $impersonating = false,
        string $prefix = 'guildforge',
        ?MediaSourceRegistryInterface $registry = null,
        ?Closure $beforeUpload = null,
    ): CloudinaryPrivateFileStore {
        $cloudinary = $this->createStub(Cloudinary::class);
        $cloudinary->method('uploadApi')->willReturn($upload ?? new CloudinaryRawUploads);

        $impersonation = $this->createStub(ImpersonationContextInterface::class);
        $impersonation->method('isActive')->willReturn($impersonating);

        if (! $registry instanceof MediaSourceRegistryInterface) {
            $registry = $this->createStub(MediaSourceRegistryInterface::class);
            $source = new FakeMediaSource('transparency.documents', [self::FOLDER]);
            $registry->method('claimingSource')->willReturnCallback(
                static fn (MediaFileId $file): ?MediaUsageSourceInterface => str_starts_with($file->value, self::FOLDER) ? $source : null,
            );
        }

        return new CloudinaryPrivateFileStore(
            static function () use ($cloudinary, $beforeUpload): Cloudinary {
                if ($beforeUpload instanceof Closure) {
                    $beforeUpload();
                }

                return $cloudinary;
            },
            new CloudinaryMediaFileIdResolver($prefix),
            $registry,
            $impersonation,
            $this->app->make(Factory::class),
            new PrivateFileKindDetector,
            new PrivateImageCleaner,
            new PrivateUploadCopies($this->privateCopiesFolder()),
        );
    }
}
