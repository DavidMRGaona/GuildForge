<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Exports;

use App\Domain\PersonalData\Exceptions\PersonalDataArchiveException;

/**
 * A new file of the copy, written piece by piece (core#1058).
 */
final readonly class ArchiveFile
{
    /**
     * @param  resource  $handle
     */
    private function __construct(private mixed $handle) {}

    public static function create(string $path): self
    {
        $handle = @fopen($path, 'xb');

        return $handle === false ? throw PersonalDataArchiveException::notWritten('file') : new self($handle);
    }

    public function append(#[\SensitiveParameter] string $text): void
    {
        // A full disk writes less than asked: a cut page must never look whole
        if (@fwrite($this->handle, $text) !== strlen($text)) {
            throw PersonalDataArchiveException::notWritten('content');
        }
    }

    /** What another file of the copy holds, without having it in memory */
    public function appendFile(string $path): void
    {
        $other = @fopen($path, 'rb');

        if ($other === false || @stream_copy_to_stream($other, $this->handle) !== filesize($path)) {
            throw PersonalDataArchiveException::notWritten('content');
        }

        fclose($other);
    }

    public function close(): void
    {
        if (! @fclose($this->handle)) {
            throw PersonalDataArchiveException::notWritten('content');
        }
    }
}
