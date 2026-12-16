<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\SystemErrors;

use App\Infrastructure\SystemErrors\SystemErrorPause;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The recorder's pause (core#955) is kept in the process and in a file, never in the cache or the
 * database, which may be what failed.
 */
final class SystemErrorPauseTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();

        $this->file = sys_get_temp_dir().'/system-errors-paused-'.uniqid('', true);
    }

    protected function tearDown(): void
    {
        if (is_file($this->file)) {
            unlink($this->file);
        }
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_a_pause_reaches_every_process_sharing_the_file_and_ends(): void
    {
        $first = new SystemErrorPause($this->file);
        $other = new SystemErrorPause($this->file);
        $this->assertFalse($other->isPaused());

        $first->pause();

        $this->assertTrue($first->isPaused());
        $this->assertTrue($other->isPaused());

        Carbon::setTestNow(Carbon::now()->addSeconds(SystemErrorPause::SECONDS + 1));
        $this->assertFalse($first->isPaused());
        $this->assertFalse((new SystemErrorPause($this->file))->isPaused());
    }

    public function test_without_a_file_the_pause_lasts_for_this_process_only(): void
    {
        $pause = new SystemErrorPause(null);
        $pause->pause();

        $this->assertTrue($pause->isPaused());
        $this->assertFalse((new SystemErrorPause(null))->isPaused());
    }

    public function test_a_file_that_cannot_be_written_or_read_throws_nothing(): void
    {
        $pause = new SystemErrorPause('/nonexistent/dir/system-errors-paused');
        $pause->pause();

        $this->assertTrue($pause->isPaused());
        $this->assertFalse((new SystemErrorPause('/nonexistent/dir/system-errors-paused'))->isPaused());

        file_put_contents($this->file, 'not a timestamp');
        $this->assertFalse((new SystemErrorPause($this->file))->isPaused());
    }
}
