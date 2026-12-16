<?php

declare(strict_types=1);

namespace App\Infrastructure\Analytics;

use Closure;
use FilesystemIterator;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Facades\Cache as CacheFacade;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Throwable;

/**
 * A mark of the files that define routes (the core's `routes/` folder and every module's, subfolders
 * included) and of
 * `bootstrap/app.php`, which defines the web group and the middleware aliases the route decisions
 * read, for the key of the decisions analytics keeps about routes. It hashes their contents (a few
 * small files), so a change to any of them gives another key whatever its
 * size or modification date: an image that normalises dates, or an edit of the same size, still
 * changes it. It does not see routes defined elsewhere (a provider, a vendor package): those follow
 * the core's version, the deployed commit, the enabled modules and the number of routes.
 *
 * Reading every file on every request would cost under PHP-FPM, so the mark is kept in the cache
 * under a key made of the version, the deployed commit and what the file system says about each
 * file (path, size, modification and change times; the change time moves with any write and cannot
 * be set back): the files are read only when one of those changes. The times have a resolution of one
 * second, so an edit of the same size made within the second of the previous read is not seen until
 * the next deploy (which replaces the files). A cache that fails is skipped.
 *
 * It never fails open: a file or folder that cannot be read gives UNREADABLE, which
 * AnalyticsExclusions never keeps in the cache (decisions are worked out per process instead) and
 * this class never keeps either.
 */
final class RouteFilesFingerprint
{
    /** What the mark says when something could not be read: its decisions are never cached */
    public const string UNREADABLE = 'unreadable';

    private const string CACHE_PREFIX = 'analytics:route-files:';

    private const int CACHE_SECONDS = 86_400;

    private ?string $value = null;

    /**
     * @param  list<string>  $directories  folders whose `*.php` files, subfolders included, define routes
     * @param  list<string>  $files  other files the route decisions depend on
     * @param  (Closure(): Cache)|null  $cache  where the mark is kept; asked for only when working it out
     * @param  string  $salt  what else tells one deploy from another (version, commit)
     */
    public function __construct(
        private readonly array $directories,
        private readonly array $files = [],
        private readonly ?Closure $cache = null,
        private readonly string $salt = '',
    ) {}

    public static function forApplication(): self
    {
        $directories = [base_path('routes')];
        $modules = config('modules.path');
        if (is_string($modules) && $modules !== '') {
            foreach (glob(rtrim($modules, '/').'/*/routes', GLOB_ONLYDIR) ?: [] as $directory) {
                $directories[] = $directory;
            }
        }

        $salt = trim((string) @file_get_contents(base_path('VERSION'))).'|'.config('updates.core.commit');

        return new self(
            $directories,
            [base_path('bootstrap/app.php')],
            static fn (): Cache => CacheFacade::store(),
            $salt,
        );
    }

    public function value(): string
    {
        return $this->value ??= $this->compute();
    }

    private function compute(): string
    {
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
            $signature = $this->signature($files);
            if ($signature === null) {
                return self::UNREADABLE;
            }

            $key = self::CACHE_PREFIX.sha1($this->salt.'|'.$signature);
            $kept = $this->kept($key);
            if ($kept !== null) {
                return $kept;
            }

            $parts = [];
            foreach ($files as $file) {
                $hash = @md5_file($file);
                if ($hash === false) {
                    return self::UNREADABLE;
                }

                $parts[] = $file.':'.$hash;
            }

            $value = sha1(implode('|', $parts));
            $this->keep($key, $value);

            return $value;
        } catch (Throwable) {
            return self::UNREADABLE;
        }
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
        // Subfolders are walked, symbolic links to folders are not (no loops); an unreadable
        // subfolder throws and the whole mark becomes UNREADABLE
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

    /**
     * What the file system says about every file: cheap to read, and any write moves the change time.
     *
     * @param  list<string>  $files
     */
    private function signature(array $files): ?string
    {
        $parts = [];
        foreach ($files as $file) {
            $stat = @stat($file);
            if ($stat === false) {
                return null;
            }

            $parts[] = $file.':'.$stat['size'].':'.$stat['mtime'].':'.$stat['ctime'];
        }

        return implode('|', $parts);
    }

    private function kept(string $key): ?string
    {
        if (! $this->cache instanceof Closure) {
            return null;
        }

        try {
            $value = ($this->cache)()->get($key);
        } catch (Throwable) {
            return null;
        }

        return is_string($value) && $value !== '' && $value !== self::UNREADABLE ? $value : null;
    }

    private function keep(string $key, string $value): void
    {
        if (! $this->cache instanceof Closure) {
            return;
        }

        try {
            ($this->cache)()->put($key, $value, self::CACHE_SECONDS);
        } catch (Throwable) {
            // Worked out again next time
        }
    }
}
