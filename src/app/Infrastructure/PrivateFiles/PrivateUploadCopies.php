<?php

declare(strict_types=1);

namespace App\Infrastructure\PrivateFiles;

/**
 * The temporary copies the private file store works on (core#1146), named at random without extension. A copy
 * of a private document must not outlive its upload, so there are three ways out of the folder (core#1148):
 * the store deletes it when it is done, a shutdown function does when a fatal error skipped that, and
 * `private-files:prune-copies`, hourly, does when neither ran.
 *
 * The shutdown function is not a certainty: PHP runs them in the order they were registered, and Laravel's
 * error handler comes first. If that one dies too (out of memory again while it renders the error), or the
 * process is killed, the copy stays until the pruning takes it.
 */
final class PrivateUploadCopies
{
    public const string PREFIX = 'private-upload-';

    /**
     * What tempnam() makes of the prefix: letters and digits, six of them or more (PHP 8.5 gives nineteen).
     * No other file is the store's.
     */
    private const string NAME_PATTERN = '/\A'.self::PREFIX.'[A-Za-z0-9]{6,}\z/';

    /** @var array<string, true> the copies this process has made and not deleted yet */
    private static array $pending = [];

    private static bool $deletesOnShutdown = false;

    private readonly string $directory;

    public function __construct(?string $directory = null)
    {
        $this->directory = $directory ?? sys_get_temp_dir();
    }

    /**
     * A whole copy of the file, readable by the site alone, or null when it cannot be made: nothing is left
     * then. The caller deletes it.
     */
    public function create(string $source): ?string
    {
        $copy = @tempnam($this->directory, self::PREFIX);

        if ($copy === false) {
            return null;
        }

        // Before copying: the copy itself may be what runs out of time
        $this->deleteOnShutdown($copy);

        if (! @copy($source, $copy) || ! $this->isWhole($copy, $source)) {
            $this->delete($copy);

            return null;
        }

        return $copy;
    }

    public function delete(string $copy): void
    {
        @unlink($copy);
        unset(self::$pending[$copy]);
    }

    /**
     * Deletes the copies last written before the given moment: an upload in progress is never that old. Only
     * regular files with the store's own names are touched, never a link.
     *
     * @return array{deleted: int, failed: int}|null null when the folder cannot be listed
     */
    public function prune(int $olderThan): ?array
    {
        $names = is_dir($this->directory) ? @scandir($this->directory) : false;

        if ($names === false) {
            return null;
        }

        $deleted = 0;
        $failed = 0;

        foreach ($names as $name) {
            if (preg_match(self::NAME_PATTERN, $name) !== 1) {
                continue;
            }

            $path = $this->directory.'/'.$name;
            clearstatcache(true, $path);

            if (is_link($path) || ! is_file($path)) {
                continue;
            }

            $writtenAt = @filemtime($path);

            if ($writtenAt === false || $writtenAt >= $olderThan) {
                continue;
            }

            if (@unlink($path)) {
                $deleted++;
            } else {
                $failed++;
            }
        }

        return ['deleted' => $deleted, 'failed' => $failed];
    }

    /**
     * copy() may report success having read only part of the source.
     */
    private function isWhole(string $copy, string $source): bool
    {
        clearstatcache(true, $copy);
        clearstatcache(true, $source);

        return @filesize($copy) === @filesize($source);
    }

    /**
     * One function for the whole process, so a long running worker does not pile them up.
     */
    private function deleteOnShutdown(string $copy): void
    {
        self::$pending[$copy] = true;

        if (self::$deletesOnShutdown) {
            return;
        }

        self::$deletesOnShutdown = true;

        register_shutdown_function(static function (): void {
            foreach (array_keys(self::$pending) as $pending) {
                @unlink($pending);
            }

            self::$pending = [];
        });
    }
}
