<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Rules;

use App\Domain\PrivateFiles\PrivateFileKind;
use App\Http\Rules\AcceptedPrivateFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Tests\Support\PrivateFiles\PrivateFileFixtures;
use Tests\TestCase;

final class AcceptedPrivateFileTest extends TestCase
{
    use PrivateFileFixtures;

    protected function tearDown(): void
    {
        $this->removePrivateFileFixtures();

        parent::tearDown();
    }

    public function test_a_file_of_an_accepted_kind_passes_whatever_its_name(): void
    {
        $this->assertSame([], $this->errors($this->xlsxFixture(name: 'acta.pdf'), [PrivateFileKind::Pdf, PrivateFileKind::Xlsx]));
    }

    public function test_a_file_of_another_kind_names_the_kinds_taken(): void
    {
        $this->assertSame(
            ['Este tipo de fichero no se admite. Tipos admitidos: PDF, XLSX.'],
            $this->errors($this->odsFixture(), [PrivateFileKind::Pdf, PrivateFileKind::Xlsx]),
        );
    }

    public function test_a_photo_passes_only_where_images_are_taken(): void
    {
        $this->assertSame([], $this->errors($this->jpegFixture(), [PrivateFileKind::Pdf, PrivateFileKind::Jpeg, PrivateFileKind::Png, PrivateFileKind::Webp]));
        $this->assertSame(
            ['Este tipo de fichero no se admite. Tipos admitidos: PDF, JPEG, PNG, WebP.'],
            $this->errors($this->odsFixture(), [PrivateFileKind::Pdf, PrivateFileKind::Jpeg, PrivateFileKind::Png, PrivateFileKind::Webp]),
        );
        $this->assertSame(['Este tipo de fichero no se admite. Tipos admitidos: PDF.'], $this->errors($this->jpegFixture(), [PrivateFileKind::Pdf]));
    }

    public function test_a_file_larger_than_the_maximum_says_the_limit(): void
    {
        $this->assertSame(['El fichero no puede pasar de 1 MB.'], $this->errors($this->pdfFixture(str_repeat('x', 1024 * 1024)), [PrivateFileKind::Pdf], 1024 * 1024));
    }

    public function test_a_maximum_above_the_stores_limit_is_a_programming_error(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new AcceptedPrivateFile([PrivateFileKind::Pdf], 11 * 1024 * 1024);
    }

    /**
     * @param  list<PrivateFileKind>  $kinds
     * @return list<string>
     */
    private function errors(string $path, array $kinds, int $maxBytes = 10 * 1024 * 1024): array
    {
        $file = new UploadedFile($path, basename($path), 'application/octet-stream', null, true);

        $errors = Validator::make(['file' => $file], ['file' => [new AcceptedPrivateFile($kinds, $maxBytes)]])->errors()->get('file');

        return array_values(array_filter($errors, is_string(...)));
    }
}
