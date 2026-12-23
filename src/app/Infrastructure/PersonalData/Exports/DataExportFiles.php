<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Exports;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LogicException;

/**
 * Where the copies of people's data wait to be downloaded (core#1058): a private disk of its own, out
 * of `public` and with no address, one flat folder of files with random names that say nothing of the
 * person. Only this class turns a stored name into a path.
 */
final readonly class DataExportFiles
{
    public const string DISK = 'personal_data_exports';

    private const string NAME_PATTERN = '/^[A-Za-z0-9]{40}\.zip$/D';

    public function newName(): string
    {
        return Str::random(40).'.zip';
    }

    /**
     * The absolute path for a new file, its folder made first, readable by its owner alone.
     */
    public function pathForNew(string $name): string
    {
        $this->disk()->makeDirectory('');
        @chmod($this->disk()->path(''), 0700);

        return $this->path($name);
    }

    /**
     * Closes the folder and its files again to anybody but their owner: a server that starts may open up
     * the whole storage folder.
     */
    public function restrict(): void
    {
        $root = rtrim($this->disk()->path(''), '/');

        if (! is_dir($root)) {
            return;
        }

        @chmod($root, 0700);
        foreach (scandir($root) ?: [] as $entry) {
            if ($this->isName($entry)) {
                @chmod($root.'/'.$entry, 0600);
            }
        }
    }

    public function exists(?string $name): bool
    {
        return $name !== null && $this->isName($name) && is_file($this->path($name));
    }

    /**
     * Null when it is not there any more or cannot be read.
     *
     * @return resource|null
     */
    public function open(?string $name)
    {
        if (! $this->exists($name)) {
            return null;
        }

        $stream = @fopen($this->path((string) $name), 'rb');

        return $stream === false ? null : $stream;
    }

    /**
     * Whether it is gone: one that was not there counts, one the disk refused to delete does not (the
     * cleaning finds it later).
     */
    public function delete(?string $name): bool
    {
        if ($name === null || ! $this->isName($name)) {
            return false;
        }

        return ! is_file($this->path($name)) || @unlink($this->path($name));
    }

    /**
     * Files and folders last touched before `$before` that no request knows: what a process that died
     * half way, or a deletion the disk refused, left behind.
     *
     * @param  list<string>  $known
     */
    public function deleteUnknown(array $known, \DateTimeInterface $before): int
    {
        $root = $this->disk()->path('');
        $deleted = 0;

        if (! is_dir($root)) {
            return 0;
        }

        foreach (scandir($root) ?: [] as $entry) {
            $path = rtrim($root, '/').'/'.$entry;
            $isWork = str_starts_with($entry, PersonalDataArchiveBuilder::WORK_PREFIX) && is_dir($path);
            $isUnknown = $this->isName($entry) && ! in_array($entry, $known, true);

            // It may have gone since the listing
            $touched = $isWork || $isUnknown ? @filemtime($path) : false;

            if ($touched === false || $touched >= $before->getTimestamp()) {
                continue;
            }

            if ($isWork ? File::deleteDirectory($path) : @unlink($path)) {
                $deleted++;
            }
        }

        return $deleted;
    }

    private function path(string $name): string
    {
        if (! $this->isName($name)) {
            throw new LogicException('Not the name of a data export file.');
        }

        return $this->disk()->path($name);
    }

    private function isName(string $name): bool
    {
        return preg_match(self::NAME_PATTERN, $name) === 1;
    }

    private function disk(): FilesystemAdapter
    {
        return Storage::disk(self::DISK);
    }
}
