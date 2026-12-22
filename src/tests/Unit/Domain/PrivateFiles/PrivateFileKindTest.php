<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\PrivateFiles;

use App\Domain\Media\UploadedImageFormats;
use App\Domain\PrivateFiles\PrivateFileKind;
use PHPUnit\Framework\TestCase;

final class PrivateFileKindTest extends TestCase
{
    public function test_the_images_taken_are_the_formats_whose_metadata_the_site_removes(): void
    {
        $images = array_filter(PrivateFileKind::cases(), static fn (PrivateFileKind $kind): bool => $kind->isImage());

        $this->assertSame(
            UploadedImageFormats::PHOTOS,
            array_values(array_map(static fn (PrivateFileKind $kind): string => $kind->mimeType(), $images)),
        );
    }

    public function test_pdfs_and_images_open_in_the_browser_and_spreadsheets_are_saved(): void
    {
        $opened = array_filter(PrivateFileKind::cases(), static fn (PrivateFileKind $kind): bool => $kind->opensInBrowser());

        $this->assertSame(
            [PrivateFileKind::Pdf, PrivateFileKind::Jpeg, PrivateFileKind::Png, PrivateFileKind::Webp],
            array_values($opened),
        );
    }

    public function test_each_kind_has_the_name_people_know_it_by(): void
    {
        $this->assertSame(
            ['PDF', 'XLSX', 'ODS', 'CSV', 'JPEG', 'PNG', 'WebP'],
            PrivateFileKind::labels(PrivateFileKind::cases()),
        );
    }
}
