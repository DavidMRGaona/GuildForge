<?php

declare(strict_types=1);

namespace Tests\Support\Testing;

/**
 * Gives each process of a parallel run its own copy of the files the framework writes on demand:
 * the compiled Blade views and the package and service provider manifests.
 *
 * Processes sharing them create the same file at the same time, and one can load it while another
 * is replacing or clearing it: a random «No such file or directory» in whatever test was running.
 * On a folder Docker mounts from macOS even an atomic rename leaves that gap.
 *
 * `php artisan test --parallel` needs none of this, so its processes are left alone: Laravel gives
 * each one its own views (setting the path here too would nest both folders), and artisan has
 * already written the manifests when they start. `vendor/bin/paratest` on its own does neither.
 */
final class ParatestProcessFiles
{
    /**
     * Clears what an earlier run left and returns the environment variables that point this process
     * to its own files: none when it keeps the usual paths.
     *
     * @param  string  $framework  the storage/framework folder
     * @param  array<array-key, mixed>  $environment
     * @return array<string, string>
     */
    public static function prepare(string $framework, array $environment): array
    {
        $token = $environment['TEST_TOKEN'] ?? null;

        if (! is_string($token) || $token === '') {
            self::clear($framework.'/views');

            return [];
        }

        if (! empty($environment['LARAVEL_PARALLEL_TESTING'])) {
            return [];
        }

        $own = $framework.'/testing/paratest_'.$token;

        // Apart from the manifests: view:clear empties the whole views folder
        if (! is_dir($own.'/views')) {
            mkdir($own.'/views', 0755, true);
        }

        self::clear($own);
        self::clear($own.'/views');

        return [
            'VIEW_COMPILED_PATH' => $own.'/views',
            'APP_PACKAGES_CACHE' => $own.'/packages.php',
            'APP_SERVICES_CACHE' => $own.'/services.php',
        ];
    }

    private static function clear(string $folder): void
    {
        foreach (glob($folder.'/*.php') ?: [] as $file) {
            @unlink($file);
        }
    }
}
