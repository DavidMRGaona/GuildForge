<?php

declare(strict_types=1);

namespace Tests\Feature\Analytics;

use App\Domain\Analytics\ValueObjects\AnalyticsPathPattern;
use App\Infrastructure\Analytics\AnalyticsExclusions;
use App\Infrastructure\Analytics\AnalyticsHeatmapRule;
use App\Infrastructure\Analytics\RouteFilesFingerprint;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Log;
use ReflectionProperty;
use Tests\TestCase;

/**
 * The mark of the files that define routes (core#995): subfolders and modules count, it is not
 * worked out again for every request, and what cannot be read is warned about once a day.
 */
final class RouteFilesFingerprintTest extends TestCase
{
    /** @var list<string> */
    private array $folders = [];

    protected function tearDown(): void
    {
        foreach ($this->folders as $folder) {
            $this->removeTree($folder);
        }

        parent::tearDown();
    }

    public function test_a_route_file_in_a_subfolder_changes_the_mark(): void
    {
        $dir = $this->folder();
        file_put_contents($dir.'/web.php', '<?php // web');
        $before = (new RouteFilesFingerprint([$dir]))->value();

        mkdir($dir.'/admin/deep', 0777, true);
        file_put_contents($dir.'/admin/deep/more.php', '<?php // one');
        $added = (new RouteFilesFingerprint([$dir]))->value();
        file_put_contents($dir.'/admin/deep/more.php', '<?php // two');
        $edited = (new RouteFilesFingerprint([$dir]))->value();

        $this->assertNotSame(RouteFilesFingerprint::UNREADABLE, $added);
        $this->assertNotSame($before, $added);
        $this->assertNotSame($added, $edited);
    }

    public function test_files_that_are_not_php_do_not_change_the_mark(): void
    {
        $dir = $this->folder();
        file_put_contents($dir.'/web.php', '<?php // web');
        $before = (new RouteFilesFingerprint([$dir]))->value();

        file_put_contents($dir.'/notes.txt', 'hello');

        $this->assertSame($before, (new RouteFilesFingerprint([$dir]))->value());
    }

    public function test_a_change_in_a_modules_routes_changes_the_application_mark(): void
    {
        $modules = $this->folder();
        mkdir($modules.'/example/routes/api', 0777, true);
        file_put_contents($modules.'/example/routes/web.php', '<?php // one');
        config(['modules.path' => $modules]);

        $before = RouteFilesFingerprint::forApplication()->value();
        file_put_contents($modules.'/example/routes/web.php', '<?php // two, longer');
        $edited = RouteFilesFingerprint::forApplication()->value();
        file_put_contents($modules.'/example/routes/api/v1.php', '<?php // sub folder');
        $nested = RouteFilesFingerprint::forApplication()->value();

        $this->assertNotSame(RouteFilesFingerprint::UNREADABLE, $before);
        $this->assertNotSame($before, $edited);
        $this->assertNotSame($edited, $nested);
    }

    public function test_the_mark_is_kept_and_not_worked_out_again(): void
    {
        $dir = $this->folder();
        file_put_contents($dir.'/web.php', '<?php // web');
        $store = new ArrayStore;
        $cache = new Repository($store);

        $value = (new RouteFilesFingerprint([$dir], [], static fn () => $cache, 'v1'))->value();

        $storage = new ReflectionProperty($store, 'storage');
        /** @var array<string, array{value: string}> $kept */
        $kept = $storage->getValue($store);
        $this->assertCount(1, $kept);
        $key = (string) array_key_first($kept);
        $cache->put($key, 'kept-from-before', 60);

        // The same files, the same salt: the mark comes from the cache, the files are not read
        $this->assertSame('kept-from-before', (new RouteFilesFingerprint([$dir], [], static fn () => $cache, 'v1'))->value());
        $this->assertNotSame($value, 'kept-from-before');

        // Another version, another file or another content: worked out again
        $this->assertSame($value, (new RouteFilesFingerprint([$dir], [], static fn () => $cache, 'v2'))->value());
        file_put_contents($dir.'/web.php', '<?php // changed');
        $this->assertNotSame('kept-from-before', (new RouteFilesFingerprint([$dir], [], static fn () => $cache, 'v1'))->value());
    }

    public function test_an_unreadable_mark_is_never_kept(): void
    {
        $store = new ArrayStore;
        $cache = new Repository($store);

        $value = (new RouteFilesFingerprint(['/no/existe'], [], static fn () => $cache, 'v1'))->value();

        $this->assertSame(RouteFilesFingerprint::UNREADABLE, $value);
        $storage = new ReflectionProperty($store, 'storage');
        $this->assertSame([], $storage->getValue($store));
    }

    public function test_a_broken_cache_still_gives_the_mark(): void
    {
        $dir = $this->folder();
        file_put_contents($dir.'/web.php', '<?php // web');
        $expected = (new RouteFilesFingerprint([$dir]))->value();

        $value = (new RouteFilesFingerprint([$dir], [], static function (): never {
            throw new \RuntimeException('no cache');
        }, 'v1'))->value();

        $this->assertSame($expected, $value);
    }

    public function test_an_unreadable_mark_warns_once_without_paths(): void
    {
        $log = Log::spy();
        $this->app->instance(RouteFilesFingerprint::class, new RouteFilesFingerprint(['/no/existe/secreto']));
        $pattern = AnalyticsPathPattern::tryFrom('/eventos');
        $this->assertNotNull($pattern);

        $exclusions = app(AnalyticsExclusions::class);
        $exclusions->cacheKey('a:');
        $exclusions->cacheKey('b:');
        app(AnalyticsHeatmapRule::class)->cacheKey($pattern);

        $log->shouldHaveReceived('warning')
            ->once()
            ->withArgs(static fn (string $message, array $context = []): bool => ! str_contains($message.json_encode($context), '/no/existe'));
    }

    public function test_a_readable_mark_does_not_warn(): void
    {
        $log = Log::spy();

        app(AnalyticsExclusions::class)->cacheKey('a:');

        $log->shouldNotHaveReceived('warning');
    }

    private function folder(): string
    {
        $dir = sys_get_temp_dir().'/fingerprint-'.bin2hex(random_bytes(4));
        mkdir($dir);

        return $this->folders[] = $dir;
    }

    private function removeTree(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            is_dir($dir.'/'.$entry) ? $this->removeTree($dir.'/'.$entry) : unlink($dir.'/'.$entry);
        }

        rmdir($dir);
    }
}
