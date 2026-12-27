<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Exports;

/**
 * The JSON file of a source, written as its batches come (core#1093): the same, to the byte, as encoding
 * all of it at once, without ever having it in memory. PersonalDataBatches already checked their order: a
 * key seen again goes on with the list before it.
 */
final class SourceJsonFile
{
    private const int FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    private const string INDENT = '    ';

    private ?string $key = null;

    /** Whether the last key holds a list, left open for what may follow */
    private bool $inList = false;

    private bool $listHasItems = false;

    /** @var list<array<string, string|int|null>> */
    private array $attachments = [];

    private function __construct(private readonly ArchiveFile $file) {}

    /**
     * @param  non-empty-array<string, string|null>  $head  what goes before `data`
     */
    public static function create(string $path, array $head): self
    {
        $json = new self(ArchiveFile::create($path));
        $json->file->append("{\n");

        foreach ($head as $key => $value) {
            $json->file->append(self::INDENT.$json->encode($key).': '.$json->encode($value).",\n");
        }

        $json->file->append(self::INDENT.'"data": {');

        return $json;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function add(#[\SensitiveParameter] array $data): void
    {
        foreach ($data as $key => $value) {
            if ($key !== $this->key) {
                $this->begin($key, is_array($value) && array_is_list($value));
            }

            if (! $this->inList) {
                $this->file->append($this->encode($value, 2));

                continue;
            }

            foreach ((array) $value as $item) {
                $this->file->append(($this->listHasItems ? ',' : '')."\n".str_repeat(self::INDENT, 3).$this->encode($item, 3));
                $this->listHasItems = true;
            }
        }
    }

    /** What became of a file of the person (core#1155), said after the data */
    public function attach(ArchivedAttachment $attachment): void
    {
        $this->attachments[] = $attachment->toJson();
    }

    public function close(): void
    {
        $this->endList();
        $this->file->append(($this->key === null ? '' : "\n".self::INDENT).'}');
        // Only when there is one: every other file stays as it always was
        $this->file->append(($this->attachments === [] ? '' : ",\n".self::INDENT.$this->encode('attachments').': '.$this->encode($this->attachments, 1))."\n}\n");
        $this->file->close();
    }

    private function begin(string $key, bool $isList): void
    {
        $this->endList();
        $this->file->append(($this->key === null ? '' : ',')."\n".str_repeat(self::INDENT, 2).$this->encode($key).': '.($isList ? '[' : ''));
        $this->key = $key;
        $this->inList = $isList;
        $this->listHasItems = false;
    }

    private function endList(): void
    {
        if ($this->inList) {
            $this->file->append(($this->listHasItems ? "\n".str_repeat(self::INDENT, 2) : '').']');
            $this->inList = false;
        }
    }

    /**
     * @param  int  $depth  how far in it goes; a line break inside a text is written as \n, so the ones there are only separate lines
     */
    private function encode(#[\SensitiveParameter] mixed $value, int $depth = 0): string
    {
        return str_replace("\n", "\n".str_repeat(self::INDENT, $depth), json_encode($value, self::FLAGS));
    }
}
