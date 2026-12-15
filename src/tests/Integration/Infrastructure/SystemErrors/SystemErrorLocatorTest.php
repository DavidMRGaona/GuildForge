<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\SystemErrors;

use App\Infrastructure\SystemErrors\SystemErrorLocator;
use ReflectionProperty;
use RuntimeException;
use Tests\TestCase;
use Throwable;

/**
 * The fingerprint's file and line are the first of the site's own code (core#955): never a vendor
 * file, relative to the root, and a module's file names its module.
 */
final class SystemErrorLocatorTest extends TestCase
{
    public function test_an_exception_thrown_in_own_code_points_at_its_line(): void
    {
        $exception = new RuntimeException('own');
        $line = __LINE__ - 1;

        $fingerprint = $this->app->make(SystemErrorLocator::class)->locate($exception);

        $this->assertSame(RuntimeException::class, $fingerprint->exceptionClass);
        $this->assertSame('tests/Integration/Infrastructure/SystemErrors/SystemErrorLocatorTest.php', $fingerprint->file);
        $this->assertSame($line, $fingerprint->line);
        $this->assertSame('core', $fingerprint->module);
        $this->assertNull($fingerprint->originFile);
    }

    public function test_vendor_frames_are_skipped_for_the_first_own_frame(): void
    {
        $exception = $this->thrownFrom(base_path('vendor/acme/lib/src/Thing.php'), 7, [
            ['file' => base_path('vendor/acme/lib/src/Caller.php'), 'line' => 3],
            ['function' => 'internal'],
            ['file' => base_path('app/Http/Controllers/ExampleController.php'), 'line' => 21],
        ]);

        $fingerprint = $this->app->make(SystemErrorLocator::class)->locate($exception);

        $this->assertSame('app/Http/Controllers/ExampleController.php', $fingerprint->file);
        $this->assertSame(21, $fingerprint->line);
        $this->assertSame('core', $fingerprint->module);
        $this->assertSame('vendor/acme/lib/src/Thing.php', $fingerprint->originFile);
        $this->assertSame(7, $fingerprint->originLine);
    }

    public function test_two_library_errors_seen_from_the_same_own_frame_do_not_share_a_fingerprint(): void
    {
        $frame = [['file' => base_path('app/Http/Middleware/Innermost.php'), 'line' => 12]];
        $locator = $this->app->make(SystemErrorLocator::class);

        $one = $locator->locate($this->thrownFrom(base_path('vendor/acme/forms/src/Field.php'), 40, $frame));
        $other = $locator->locate($this->thrownFrom(base_path('vendor/acme/mail/src/Sender.php'), 90, $frame));

        $this->assertSame($one->file, $other->file);
        $this->assertNotSame($one->hash(), $other->hash());
    }

    public function test_a_modules_file_names_the_module_and_its_own_vendor_is_skipped(): void
    {
        config(['modules.path' => base_path('modules')]);
        $exception = $this->thrownFrom(base_path('modules/forum/vendor/acme/x/Y.php'), 1, [
            ['file' => base_path('modules/forum/src/Services/Posts.php'), 'line' => 88],
        ]);

        $fingerprint = $this->app->make(SystemErrorLocator::class)->locate($exception);

        $this->assertSame('modules/forum/src/Services/Posts.php', $fingerprint->file);
        $this->assertSame(88, $fingerprint->line);
        $this->assertSame('forum', $fingerprint->module);
    }

    public function test_without_own_code_the_exceptions_own_file_is_kept_without_the_servers_path(): void
    {
        $exception = $this->thrownFrom('/usr/share/php/Somewhere/Lib.php', 5, [
            ['file' => base_path('vendor/acme/lib/src/Caller.php'), 'line' => 3],
        ]);

        $fingerprint = $this->app->make(SystemErrorLocator::class)->locate($exception);

        $this->assertSame('Lib.php', $fingerprint->file);
        $this->assertSame(5, $fingerprint->line);
        $this->assertNull($fingerprint->originFile);
    }

    /**
     * @param  list<array<string, mixed>>  $trace
     */
    private function thrownFrom(string $file, int $line, array $trace): Throwable
    {
        $exception = new RuntimeException('somewhere else');
        foreach (['file' => $file, 'line' => $line] as $name => $value) {
            (new ReflectionProperty(\Exception::class, $name))->setValue($exception, $value);
        }
        (new ReflectionProperty(\Exception::class, 'trace'))->setValue($exception, $trace);

        return $exception;
    }
}
