<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\SystemErrors;

use App\Infrastructure\Database\DiscreetPostgresConnection;
use App\Infrastructure\Filament\KeepTablesOnAPageWithRows;
use App\Infrastructure\Mail\Failures\FailureNotingMailer;
use App\Infrastructure\SystemErrors\SystemErrorLocator;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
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
     * What only wraps the library (core#1291) is in the trace of every query and every mail: taken for
     * where it happened, all of them would be one error.
     *
     * @param  class-string  $wrapper
     */
    #[DataProvider('wrappers')]
    public function test_what_only_wraps_the_library_is_skipped(string $wrapper, string $function): void
    {
        $file = (new ReflectionClass($wrapper))->getFileName();
        $exception = $this->thrownFrom(base_path('vendor/acme/lib/src/Thing.php'), 7, [
            ['file' => $file, 'line' => 30, 'function' => $function],
            ['file' => base_path('app/Http/Controllers/ExampleController.php'), 'line' => 21, 'function' => 'get'],
        ]);

        $fingerprint = $this->app->make(SystemErrorLocator::class)->locate($exception);

        $this->assertSame('app/Http/Controllers/ExampleController.php', $fingerprint->file);
        $this->assertSame(21, $fingerprint->line);
        $this->assertSame('vendor/acme/lib/src/Thing.php', $fingerprint->originFile);
    }

    /**
     * @return iterable<string, array{class-string, string}>
     */
    public static function wrappers(): iterable
    {
        yield 'a query' => [DiscreetPostgresConnection::class, 'run'];
        yield 'a mail' => [FailureNotingMailer::class, 'send'];
        yield 'a list of the panel' => [KeepTablesOnAPageWithRows::class, 'getTableRecords'];
    }

    public function test_the_mailer_is_still_where_a_mail_that_did_not_leave_failed(): void
    {
        $exception = $this->thrownFrom(base_path('vendor/acme/lib/src/Thing.php'), 7, [
            ['file' => (new ReflectionClass(FailureNotingMailer::class))->getFileName(), 'line' => 30, 'function' => 'sendSymfonyMessage'],
        ]);

        $this->assertSame(
            'app/Infrastructure/Mail/Failures/FailureNotingMailer.php',
            $this->app->make(SystemErrorLocator::class)->locate($exception)->file,
        );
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
