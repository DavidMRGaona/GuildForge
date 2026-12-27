<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Exports;

use App\Application\PersonalData\DTOs\PersonalDataAttachmentDTO;
use App\Domain\PersonalData\Exceptions\PersonalDataArchiveException;
use Psr\Http\Message\StreamInterface;
use Throwable;

/**
 * The files of the person inside one ZIP (core#1155), copied to its working folder one by one while there
 * is room. One that does not fit is not even opened, and a smaller one after it may still fit.
 */
final class ArchiveAttachments
{
    /** Folder of the files inside the ZIP, with one of its own for each source */
    private const string FOLDER = 'archivos/';

    private const int CHUNK_BYTES = 1024 * 1024;

    /** A copy never takes the last of the disk, which the rest of the site needs too */
    private const int SPARE_DISK_BYTES = 512 * 1024 * 1024;

    /** @var array<string, string> path on the disk => name inside the ZIP */
    private array $files = [];

    /** @var array<string, ArchiveFileNames> by source */
    private array $names = [];

    private int $bytes = 0;

    private int $leftOut = 0;

    /**
     * @param  string  $work  the folder where the ZIP is being prepared
     * @param  int  $maxBytes  how much all of them may take together
     */
    public function __construct(
        private readonly string $work,
        private readonly int $maxBytes,
    ) {}

    /**
     * @param  string  $source  its key, already checked: it names a folder
     *
     * @throws UnreadableAttachmentException
     * @throws PersonalDataArchiveException when it cannot be written
     */
    public function take(string $source, PersonalDataAttachmentDTO $attachment): ArchivedAttachment
    {
        if ($attachment->bytes > $this->maxBytes - $this->bytes) {
            $this->leftOut++;

            return new ArchivedAttachment($attachment, ArchivedAttachment::LEFT_OUT, ArchiveFileNames::safe($attachment->name, $attachment->contentType));
        }

        $this->assertDiskHasRoomFor($attachment->bytes);
        $content = $this->reading($attachment->open(...));

        if ($content === null) {
            return new ArchivedAttachment($attachment, ArchivedAttachment::GONE, ArchiveFileNames::safe($attachment->name, $attachment->contentType));
        }

        // Numbered: the name somebody gave it never names anything on the server
        $path = $this->work.'/file-'.count($this->files);
        $this->copy($content, $path, $attachment->bytes);

        $name = ($this->names[$source] ??= new ArchiveFileNames)->next($attachment->name, $attachment->contentType);
        $file = self::FOLDER.$source.'/'.$name;
        $this->files[$path] = $file;
        $this->bytes += $attachment->bytes;

        return new ArchivedAttachment($attachment, ArchivedAttachment::INCLUDED, $name, $file);
    }

    /**
     * @return array<string, string> path on the disk => name inside the ZIP
     */
    public function files(): array
    {
        return $this->files;
    }

    public function bytes(): int
    {
        return $this->bytes;
    }

    public function leftOut(): int
    {
        return $this->leftOut;
    }

    /**
     * What the source gives is read apart from what is written here: a full disk is not its fault.
     *
     * @param  resource|StreamInterface  $content
     */
    private function copy(mixed $content, string $path, int $expected): void
    {
        $file = ArchiveFile::create($path);
        $copied = 0;

        try {
            while ($copied <= $expected) {
                $chunk = $this->reading(static fn (): string => $content instanceof StreamInterface
                    ? ($content->eof() ? '' : $content->read(self::CHUNK_BYTES))
                    : (string) fread($content, self::CHUNK_BYTES));

                // The end, or a source that stopped answering: the size tells one from the other
                if ($chunk === '') {
                    break;
                }

                $file->append($chunk);
                $copied += strlen($chunk);
            }
        } finally {
            $content instanceof StreamInterface ? $content->close() : fclose($content);
        }

        $file->close();

        if ($copied !== $expected) {
            throw UnreadableAttachmentException::cut();
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $read
     * @return T
     */
    private function reading(callable $read): mixed
    {
        try {
            return $read();
        } catch (Throwable $exception) {
            throw UnreadableAttachmentException::because($exception);
        }
    }

    /** They are there twice until the ZIP is closed: on their own, and inside it */
    private function assertDiskHasRoomFor(int $bytes): void
    {
        $free = @disk_free_space($this->work);

        if ($free !== false && $free < $this->bytes + 2 * $bytes + self::SPARE_DISK_BYTES) {
            throw PersonalDataArchiveException::notWritten('space');
        }
    }
}
