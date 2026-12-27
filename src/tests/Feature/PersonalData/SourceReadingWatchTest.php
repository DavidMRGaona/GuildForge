<?php

declare(strict_types=1);

namespace Tests\Feature\PersonalData;

use App\Infrastructure\PersonalData\SourceReadingWatch;
use Closure;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Facades\Log;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Knowing which source a process was reading when it died (core#1093).
 */
final class SourceReadingWatchTest extends TestCase
{
    public function test_a_process_that_dies_reading_a_source_leaves_its_key_and_nothing_else(): void
    {
        $this->travelTo('2026-12-27 10:00:00');
        $log = Log::spy();

        $this->watch()->during('forum.posts', fn () => $this->watch()->ended());

        $unfinished = $this->watch()->lastUnfinished();
        $this->assertSame('forum.posts', $unfinished?->source);
        $this->assertSame(now()->getTimestamp(), $unfinished->at->getTimestamp());
        $log->shouldHaveReceived('error')->once()->withArgs(static fn (string $message, array $context): bool => $context === ['key' => 'forum.posts']);

        $this->travel(8)->days();
        $this->assertNull($this->watch()->lastUnfinished(), 'A week later it is old news.');
    }

    /**
     * @return iterable<string, array{Closure(SourceReadingWatch): mixed}>
     */
    public static function endsThatAreNotOurs(): iterable
    {
        yield 'nothing was read' => [static fn (SourceReadingWatch $watch) => $watch->ended()];
        yield 'it died once the source was read' => [static function (SourceReadingWatch $watch): void {
            $watch->during('forum.posts', static fn (): null => null);
            $watch->ended();
        }];
        yield 'the source only threw' => [static function (SourceReadingWatch $watch): void {
            rescue(static fn () => $watch->during('forum.posts', static fn () => throw new RuntimeException('x')), report: false);
            $watch->ended();
        }];
    }

    /**
     * @param  Closure(SourceReadingWatch): mixed  $end
     */
    #[DataProvider('endsThatAreNotOurs')]
    public function test_any_other_end_blames_no_source(Closure $end): void
    {
        $end($this->watch());

        $this->assertNull($this->watch()->lastUnfinished());
    }

    public function test_whoever_writes_it_down_is_told_before_each_source_and_only_while_it_works(): void
    {
        $told = [];
        $watch = $this->watch();
        $watch->telling(static function (?string $key) use (&$told): void {
            $told[] = $key;
        }, static function () use ($watch, &$told): void {
            $watch->during('core.account', static function () use (&$told): void {
                $told[] = 'read';
            });
            $watch->during('forum.posts', static fn (): null => null);
        });
        $watch->during('surveys.answers', static fn (): null => null);

        $this->assertSame(['core.account', 'read', null, 'forum.posts', null], $told, 'Once read, whatever dies next is not its fault.');
    }

    /** A copy somebody asked for keeps it in its own row, and «Privacidad» tells it: once is enough */
    public function test_what_somebody_already_wrote_down_goes_to_the_log_alone(): void
    {
        $log = Log::spy();

        $this->watch()->telling(static fn (): null => null, fn () => $this->watch()->during('forum.posts', fn () => $this->watch()->ended()));

        $log->shouldHaveReceived('error')->once();
        $this->assertNull($this->watch()->lastUnfinished());
    }

    /**
     * A process of its own that really runs out of memory: nothing else shows that PHP gets to say it, with
     * the framework drawing its error page before.
     */
    public function test_a_process_really_out_of_memory_says_where_it_stopped(): void
    {
        $said = tempnam(sys_get_temp_dir(), 'watch');
        $process = new Process([PHP_BINARY, '-d', 'memory_limit=128M', base_path('tests/Support/PersonalData/dies-reading-a-source.php'), $said], base_path(), ['APP_ENV' => 'testing', 'CACHE_STORE' => 'file', 'LOG_CHANNEL' => 'null', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:'], timeout: 60);
        $process->run();

        $this->assertNotSame(0, $process->getExitCode());
        $this->assertSame('core.endless', file_get_contents((string) $said), $process->getOutput());
        unlink((string) $said);
    }

    /** It only helps when the reading does not end: failing itself, it must not be what stops it */
    public function test_failing_to_write_it_down_stops_nothing(): void
    {
        $cache = Mockery::mock(Cache::class);
        $cache->shouldReceive('get', 'put')->andThrow(new RuntimeException('down'));
        $this->app->instance(Cache::class, $cache);
        $watch = $this->watch();

        $read = [];
        $watch->telling(static fn () => throw new RuntimeException('down'), static function () use ($watch, &$read): void {
            $watch->during('forum.posts', static function () use (&$read): void {
                $read[] = 'forum.posts';
            });
        });
        $this->assertSame(['forum.posts'], $read);
        $watch->during('forum.posts', static fn () => $watch->ended());
        $this->assertNull($watch->lastUnfinished());
    }

    private function watch(): SourceReadingWatch
    {
        return $this->app->make(SourceReadingWatch::class);
    }
}
