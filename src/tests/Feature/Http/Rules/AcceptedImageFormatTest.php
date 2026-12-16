<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Rules;

use App\Domain\Media\UploadedImageFormats;
use App\Http\Rules\AcceptedImageFormat;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Images\ImageFixtures;
use Tests\TestCase;

/**
 * core#968: the type is read from the bytes. An SVG may begin with an XML prolog, comments or a doctype
 * before its root element, but a page that only holds an `<svg>` somewhere is not an SVG.
 */
final class AcceptedImageFormatTest extends TestCase
{
    /** @var list<string> */
    private array $temporaryFiles = [];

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
    public static function svgs(): array
    {
        $svg = ImageFixtures::svg();

        return [
            'Bare' => [$svg],
            'With an XML prolog' => ['<?xml version="1.0" encoding="UTF-8"?>'."\n".$svg],
            'With a comment first' => ["<!-- Logo de la asociación -->\n".$svg],
            'With a doctype' => ['<?xml version="1.0"?><!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd">'."\n<!-- a -->\n".$svg],
            'With a byte order mark' => ["\u{FEFF}".$svg],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function notSvgs(): array
    {
        return [
            'An HTML page holding an SVG' => ['<!DOCTYPE html><html><body><p>Hola</p><svg xmlns="http://www.w3.org/2000/svg"></svg></body></html>'],
            'A fragment with text before the SVG' => ['<p>Hola</p><svg xmlns="http://www.w3.org/2000/svg"></svg>'],
            'XML of another kind' => ['<?xml version="1.0"?><feed><svg/></feed>'],
            'Plain text' => ['svg'],
        ];
    }

    #[DataProvider('svgs')]
    public function test_an_svg_is_taken_where_svg_is(string $contents): void
    {
        $this->assertTrue($this->passes($contents, UploadedImageFormats::LOGOS));
    }

    #[DataProvider('svgs')]
    public function test_an_svg_is_refused_where_svg_is_not(string $contents): void
    {
        $this->assertFalse($this->passes($contents, UploadedImageFormats::IMAGES));
    }

    #[DataProvider('notSvgs')]
    public function test_something_that_only_holds_an_svg_is_not_one(string $contents): void
    {
        $this->assertFalse($this->passes($contents, UploadedImageFormats::LOGOS));
    }

    public function test_a_file_that_is_not_an_image_is_left_to_other_rules_only_when_asked(): void
    {
        $this->assertFalse($this->passes('%PDF-1.4', UploadedImageFormats::IMAGES));
        $this->assertTrue($this->passes('%PDF-1.4', UploadedImageFormats::IMAGES, onlyImages: true));
        $this->assertFalse($this->passes(ImageFixtures::heic(), UploadedImageFormats::IMAGES, onlyImages: true));
    }

    /**
     * @param  list<string>  $formats
     */
    private function passes(string $contents, array $formats, bool $onlyImages = false): bool
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'image-rule');
        file_put_contents($path, $contents);
        $this->temporaryFiles[] = $path;

        return Validator::make(
            ['file' => new UploadedFile($path, 'logo.svg', 'image/svg+xml', null, true)],
            ['file' => [new AcceptedImageFormat($formats, $onlyImages)]],
        )->passes();
    }
}
