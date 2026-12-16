<?php

declare(strict_types=1);

namespace App\Infrastructure\Analytics;

use Throwable;

/**
 * A cheap mark of the files that define routes (the core's `routes/` folder and every module's),
 * for the key of the decisions analytics keeps about routes. A deploy that changes a route changes
 * a file (its size or, at the very least, its modification time), so a decision made before it is
 * never read after it, even when no commit is known and routes are not cached. A few `stat` calls,
 * made once per process; no file is opened.
 *
 * It never fails open: a folder that cannot be read gives a value of its own every time, so what
 * depends on it is worked out again instead of reusing an old decision.
 */
final class RouteFilesFingerprint
{
    private ?string $value = null;

    /**
     * @param  list<string>  $directories  folders whose `*.php` files define routes (searched one level into each module)
     */
    public function __construct(private readonly array $directories) {}

    public static function forApplication(): self
    {
        $directories = [base_path('routes')];
        $modules = config('modules.path');
        if (is_string($modules) && $modules !== '') {
            foreach (glob(rtrim($modules, '/').'/*/routes', GLOB_ONLYDIR) ?: [] as $directory) {
                $directories[] = $directory;
            }
        }

        return new self($directories);
    }

    public function value(): string
    {
        return $this->value ??= $this->compute();
    }

    private function compute(): string
    {
        $parts = [];

        try {
            foreach ($this->directories as $directory) {
                $files = glob(rtrim($directory, '/').'/*.php');
                if ($files === false || ! is_dir($directory)) {
                    return 'unreadable:'.bin2hex(random_bytes(8));
                }

                sort($files);
                foreach ($files as $file) {
                    $stat = @stat($file);
                    if ($stat === false) {
                        return 'unreadable:'.bin2hex(random_bytes(8));
                    }

                    $parts[] = $file.':'.$stat['size'].':'.$stat['mtime'];
                }
            }
        } catch (Throwable) {
            return 'unreadable:'.bin2hex(random_bytes(8));
        }

        return sha1(implode('|', $parts));
    }
}
