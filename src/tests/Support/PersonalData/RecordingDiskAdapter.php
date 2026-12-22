<?php

declare(strict_types=1);

namespace Tests\Support\PersonalData;

use League\Flysystem\Config;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use RuntimeException;

/**
 * A disk that keeps nothing and notes what is asked to change (core#1057). Every file exists, so code
 * that checks before deleting is caught too.
 */
final class RecordingDiskAdapter implements FilesystemAdapter
{
    /** @var list<string> */
    public array $changes = [];

    public function fileExists(string $path): bool
    {
        return true;
    }

    public function directoryExists(string $path): bool
    {
        return true;
    }

    public function write(string $path, string $contents, Config $config): void
    {
        $this->changes[] = 'file written: '.$path;
    }

    public function writeStream(string $path, $contents, Config $config): void
    {
        $this->changes[] = 'file written: '.$path;
    }

    public function read(string $path): string
    {
        return '';
    }

    public function readStream(string $path)
    {
        return fopen('php://memory', 'r') ?: throw new RuntimeException('No memory stream.');
    }

    public function delete(string $path): void
    {
        $this->changes[] = 'file deleted: '.$path;
    }

    public function deleteDirectory(string $path): void
    {
        $this->changes[] = 'folder deleted: '.$path;
    }

    public function createDirectory(string $path, Config $config): void
    {
        $this->changes[] = 'folder created: '.$path;
    }

    public function setVisibility(string $path, string $visibility): void
    {
        $this->changes[] = 'visibility changed: '.$path;
    }

    public function visibility(string $path): FileAttributes
    {
        return new FileAttributes($path, visibility: 'public');
    }

    public function mimeType(string $path): FileAttributes
    {
        return new FileAttributes($path, mimeType: 'application/octet-stream');
    }

    public function lastModified(string $path): FileAttributes
    {
        return new FileAttributes($path, lastModified: 0);
    }

    public function fileSize(string $path): FileAttributes
    {
        return new FileAttributes($path, 0);
    }

    public function listContents(string $path, bool $deep): iterable
    {
        return [];
    }

    public function move(string $source, string $destination, Config $config): void
    {
        $this->changes[] = 'file moved: '.$source;
    }

    public function copy(string $source, string $destination, Config $config): void
    {
        $this->changes[] = 'file copied: '.$source;
    }
}
