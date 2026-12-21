<?php

declare(strict_types=1);

namespace Tests\Support\Testing;

/**
 * Gives each process of a parallel run its own compiled Blade views.
 *
 * Processes sharing one folder compile the same views at the same time, and one can load a file
 * another is replacing or clearing: a random «No such file or directory» in whatever test was
 * rendering. On a folder Docker mounts from macOS even an atomic rename leaves that gap.
 *
 * `php artisan test --parallel` already does this (Laravel's TestViews, one test_<n> folder per
 * process), so its processes are left alone: setting the path there too would nest both folders.
 * `vendor/bin/paratest` on its own does not.
 */
final class CompiledViewsFolder
{
    /**
     * Clears the compiled views this process will use and returns its own folder, or null when it
     * keeps the one the configuration names.
     *
     * @param  array<array-key, mixed>  $environment
     */
    public static function prepare(string $shared, array $environment): ?string
    {
        $token = $environment['TEST_TOKEN'] ?? null;

        if (! is_string($token) || $token === '') {
            self::clear($shared);

            return null;
        }

        if (! empty($environment['LARAVEL_PARALLEL_TESTING'])) {
            return null;
        }

        $own = $shared.'/paratest_'.$token;

        if (! is_dir($own)) {
            mkdir($own, 0755, true);
        }

        self::clear($own);

        return $own;
    }

    private static function clear(string $folder): void
    {
        foreach (glob($folder.'/*.php') ?: [] as $file) {
            @unlink($file);
        }
    }
}
