<?php

declare(strict_types=1);

namespace App\Application\PersonalData\DTOs;

use Closure;
use InvalidArgumentException;
use LogicException;
use Psr\Http\Message\StreamInterface;
use UnexpectedValueException;

/**
 * A file the person sent, for the copy of their data (core#1155): what it is called, its kind and its
 * size, without its content. The content is asked for one file at a time while the ZIP is written, and
 * never when somebody is only looked up. The name is as the person gave it: the copy makes it safe.
 */
final readonly class PersonalDataAttachmentDTO
{
    /**
     * @param  string  $contentType  as the source knows it (`image/jpeg`), for the JSON version
     * @param  int  $bytes  exactly how much it takes: another amount means it was read badly, and the copy fails
     * @param  Closure(): (resource|StreamInterface|false|null)  $content  opens it from the start; null only when it is known to be gone. What cannot be told or read is an exception, or false
     */
    public function __construct(
        public string $name,
        public string $contentType,
        public int $bytes,
        private Closure $content,
    ) {
        if (trim($name) === '' || ! mb_check_encoding($name, 'UTF-8')) {
            throw new InvalidArgumentException('A file of a person needs a name in UTF-8.');
        }

        if (preg_match('#^[\w.+-]+/[\w.+-]+$#D', $contentType) !== 1) {
            throw new InvalidArgumentException('A file of a person says its content type.');
        }

        if ($bytes < 0) {
            throw new InvalidArgumentException('A file of a person says how much it takes.');
        }
    }

    /**
     * @return resource|StreamInterface|null null when it is not there any more
     *
     * @throws UnexpectedValueException when it is there and does not open; or whatever the source throws
     */
    public function open(): mixed
    {
        $content = ($this->content)();

        // What fopen() gives when it cannot is no answer: only null says that the file is gone
        if ($content !== null && ! $content instanceof StreamInterface && ! is_resource($content)) {
            throw new UnexpectedValueException('A file of a person opens as a stream.');
        }

        return $content;
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        // People put their names in the names of their files
        return ['contentType' => $this->contentType, 'bytes' => $this->bytes];
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new LogicException('A file of a person is asked for again, never kept.');
    }
}
