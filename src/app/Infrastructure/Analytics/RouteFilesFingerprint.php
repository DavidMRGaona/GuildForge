<?php

declare(strict_types=1);

namespace App\Infrastructure\Analytics;

use Throwable;

/**
 * A mark of the files that define routes (the core's `routes/` folder and every module's) and of
 * `bootstrap/app.php`, which defines the web group and the middleware aliases the route decisions
 * read, for the key of the decisions analytics keeps about routes. It hashes their contents (a few
 * small files, read once per process), so a change to any of them gives another key whatever its
 * size or modification date: an image that normalises dates, or an edit of the same size, still
 * changes it. It does not see routes defined elsewhere (a provider, a vendor package): those follow
 * the core's version, the deployed commit, the enabled modules and the number of routes.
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
     * @param  list<string>  $directories  folders whose `*.php` files define routes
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
                $found = is_dir($directory) ? glob(rtrim($directory, '/').'/*.php') : false;
                if ($found === false) {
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
}
