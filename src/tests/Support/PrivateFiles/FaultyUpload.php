<?php

declare(strict_types=1);

namespace Tests\Support\PrivateFiles;

use RuntimeException;

/**
 * An upload that fails while it is being copied: `faulty-upload://` answers like a readable file of SIZE
 * bytes, and then either cannot be opened or gives only part of them, as a disk that fails midway would.
 */
final class FaultyUpload
{
    public const int SIZE = 500;

    private const string SCHEME = 'faulty-upload';

    private const int REGULAR_FILE_READABLE = 0100644;

    /** @var resource|null set by PHP */
    public $context;

    private bool $given = false;

    public static function cannotBeOpened(): string
    {
        return self::register().'://unopenable';
    }

    public static function breaksOffMidway(): string
    {
        return self::register().'://truncated';
    }

    public function stream_open(string $path): bool
    {
        return str_ends_with($path, '://truncated');
    }

    public function stream_read(): string
    {
        if ($this->given) {
            return '';
        }
        $this->given = true;

        return '%PDF-1.4 only the beginning';
    }

    public function stream_eof(): bool
    {
        return $this->given;
    }

    /**
     * @return array<string, int>
     */
    public function stream_stat(): array
    {
        return $this->stat();
    }

    /**
     * @return array<string, int>
     */
    public function url_stat(): array
    {
        return $this->stat();
    }

    /**
     * @return array<string, int>
     */
    private function stat(): array
    {
        return ['mode' => self::REGULAR_FILE_READABLE, 'size' => self::SIZE, 'uid' => getmyuid() ?: 0, 'gid' => getmygid() ?: 0];
    }

    private static function register(): string
    {
        if (! in_array(self::SCHEME, stream_get_wrappers(), true) && ! stream_wrapper_register(self::SCHEME, self::class)) {
            throw new RuntimeException('The faulty upload wrapper could not be registered.');
        }

        return self::SCHEME;
    }
}
