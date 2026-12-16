<?php

declare(strict_types=1);

namespace App\Infrastructure\Analytics;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Throwable;

/**
 * A mark of the files that define routes (the `.php` files of the core's `routes/` folder and of
 * every module's, subfolders included) and of `bootstrap/app.php`, which defines the web group and
 * the middleware aliases the route decisions read. It is the key part of the decisions analytics
 * keeps about routes.
 *
 * It hashes the contents of those files (a few small files the operating system keeps in memory),
 * so a change to any of them gives another mark whatever its size or modification date. The mark
 * is worked out once per process (one request under PHP-FPM) and is not cached: a cache round trip
 * costs as much as hashing small files. Subfolders that are symbolic links are not walked, so
 * nothing under them counts. It does not see routes defined elsewhere (a provider, a vendor
 * package): those follow the core's version, the deployed commit, the enabled modules and the
 * number of routes.
 *
 * It never fails open: a file or folder that cannot be read gives UNREADABLE, which
 * AnalyticsExclusions never keeps in the cache (decisions are worked out per process instead).
 */
final class RouteFilesFingerprint
{
    /** What the mark says when something could not be read: its decisions are never cached */
    public const string UNREADABLE = 'unreadable';

    private ?string $value = null;

    /**
     * @param  list<string>  $directories  folders whose `.php` files, subfolders included, define routes
     * @param  list<string>  $files  other files the route decisions depend on
     */
    public function __construct(private readonly array $directories, private readonly array $files = []) {}

    public static function forApplication(): self
    {
        $directories = [base_path('routes')];
        $modules = config('modules.path');
        if (is_string($modules) && $modules !== '') {
            foreach (glob(rtrim($modules, '/').'/*/routes', GLOB_ONLYDIR) ?: [] as $directory) {
                $directories[] = $directory;
            }
        }

        return new self($directories, [base_path('bootstrap/app.php')]);
    }

    public function value(): string
    {
        return $this->value ??= $this->compute();
    }

    private function compute(): string
    {
        $parts = [];

        try {
            $files = $this->files;
            foreach ($this->directories as $directory) {
                $found = $this->phpFilesIn($directory);
                if ($found === null) {
                    return self::UNREADABLE;
                }

                $files = [...$files, ...$found];
            }

            sort($files);
            foreach ($files as $file) {
                $hash = @md5_file($file);
                if ($hash === false) {
                    return self::UNREADABLE;
                }

                $parts[] = $file.':'.$hash;
            }
        } catch (Throwable) {
            return self::UNREADABLE;
        }

        return sha1(implode('|', $parts));
    }

    /**
     * @return list<string>|null null when the folder or any subfolder cannot be read
     */
    private function phpFilesIn(string $directory): ?array
    {
        if (! is_dir($directory)) {
            return null;
        }

        $files = [];
        // Symbolic links to folders are not followed (no loops); an unreadable subfolder throws
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
            rtrim($directory, '/'),
            FilesystemIterator::SKIP_DOTS | FilesystemIterator::UNIX_PATHS,
        ));
        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && strtolower($file->getExtension()) === 'php') {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }
}
