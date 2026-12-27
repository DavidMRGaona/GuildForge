<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\PersonalData\Exports;

use App\Infrastructure\PersonalData\Exports\SourceJsonFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Written piece by piece, the JSON of a source is the one of before (core#1093), to the byte.
 */
final class SourceJsonFileTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();

        $this->path = sys_get_temp_dir().'/source-json-'.bin2hex(random_bytes(8)).'.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->path);

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function data(): iterable
    {
        yield 'nothing' => [[]];
        yield 'an empty list' => [['messages' => []]];
        yield 'empty lists around something' => [['a' => [], 'b' => 1, 'c' => []]];
        yield 'plain values' => [['a' => 'Ana Muñoz', 'b' => 1, 'c' => 1.0, 'd' => true, 'e' => null, 'f' => '']];
        yield 'an object' => [['options' => ['theme' => 'dark', 'sizes' => [1, 2]]]];
        yield 'rows' => [['messages' => [
            ['body' => "Dos\nlíneas, \"comillas\" y https://example.com/a", 'tags' => [], 'more' => ['a' => [1, [2]]]],
            ['body' => "\u{2028}\t\\n", 'tags' => ['x', 'y']],
        ], 'who' => 'anyone', 'ids' => [1, 2.50, null, 'x', [], ['k' => 'v']]]];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    #[DataProvider('data')]
    public function test_it_is_the_same_as_encoding_it_all_at_once(array $data): void
    {
        $head = ['source' => 'core.account', 'label' => 'Tu "cuenta"', 'exported_at' => '2026-12-27T10:00:00+01:00'];
        $expected = json_encode([...$head, 'data' => (object) $data], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)."\n";

        $this->assertSame($expected, $this->written($head, [$data]), 'All at once');
        $this->assertSame($expected, $this->written($head, $this->itemByItem($data)), 'A batch for each item');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    private function itemByItem(array $data): array
    {
        $batches = [];

        foreach ($data as $key => $value) {
            if (is_array($value) && array_is_list($value) && $value !== []) {
                array_push($batches, ...array_map(static fn (mixed $item): array => [$key => [$item]], $value));
            } else {
                $batches[] = [$key => $value];
            }
        }

        return $batches;
    }

    /**
     * @param  non-empty-array<string, string|null>  $head
     * @param  list<array<string, mixed>>  $batches
     */
    private function written(array $head, array $batches): string
    {
        @unlink($this->path);
        $json = SourceJsonFile::create($this->path, $head);

        foreach ($batches as $batch) {
            $json->add($batch);
        }

        $json->close();

        return (string) file_get_contents($this->path);
    }
}
