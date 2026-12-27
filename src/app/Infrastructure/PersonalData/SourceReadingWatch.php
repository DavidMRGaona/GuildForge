<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData;

use App\Application\PersonalData\DTOs\UnfinishedReadingDTO;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;
use WeakReference;

/**
 * Which personal data source is being read right now (core#1093). A process that runs out of memory or of
 * time dies there and no `catch` hears of it, so the reader says it before each source: whoever has to
 * write it down first is told (telling()), and when PHP itself ends the process the log gets the key, and
 * the panel too unless somebody had already written it down. Never whose data it was. One per process.
 */
final class SourceReadingWatch
{
    private const string CACHE_KEY = 'personal_data:unfinished';

    private const int REMEMBERED_DAYS = 7;

    /** Out of memory, the handler needs some to say so */
    private const int ROOM_TO_FINISH = 32 * 1024 * 1024;

    /** @var WeakReference<self>|null weak, so a finished application is not kept for the end of the process */
    private static ?WeakReference $last = null;

    private static bool $listening = false;

    private ?string $reading = null;

    /** @var (Closure(string|null): void)|null */
    private ?Closure $listener = null;

    public function __construct(private readonly Container $container) {}

    /**
     * @template T
     *
     * @param  Closure(string|null): void  $listener  told the key of each source before it is read, and null once
     *                                                it ends: what dies later is no source's fault
     * @param  Closure(): T  $work
     * @return T
     */
    public function telling(Closure $listener, Closure $work): mixed
    {
        $before = $this->listener;
        $this->listener = $listener;

        try {
            return $work();
        } finally {
            $this->listener = $before;
        }
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     */
    public function during(string $key, Closure $read): mixed
    {
        $before = $this->reading;
        $this->reading = $key;
        $this->listenToTheEnd();

        try {
            $this->tell($key);

            return $read();
        } finally {
            $this->reading = $before;
            $this->tell($before);
        }
    }

    /** The last one, for a week. Null when there was none, or it cannot be told */
    public function lastUnfinished(): ?UnfinishedReadingDTO
    {
        try {
            $stored = $this->container->make(Cache::class)->get(self::CACHE_KEY);
        } catch (Throwable) {
            return null;
        }

        return is_array($stored) && is_string($stored['source'] ?? null) && is_int($stored['at'] ?? null)
            ? new UnfinishedReadingDTO($stored['source'], CarbonImmutable::createFromTimestamp($stored['at'], (string) config('app.timezone')))
            : null;
    }

    /**
     * The process ends. A source still being read then is where it died: whatever ends well or throws has
     * been through the `finally` of during(). error_get_last() would not tell, since whoever draws the error
     * page comes first and leaves its own there.
     *
     * @internal
     */
    public function ended(): void
    {
        if ($this->reading === null) {
            return;
        }

        $key = $this->reading;
        $this->reading = null;

        try {
            Log::error('The process ended while a personal data source was being read, out of memory or of time.', ['key' => $key]);

            // Written down already, and told where it belongs: a copy somebody asked for, in «Privacidad»
            if ($this->listener instanceof Closure) {
                return;
            }

            $this->container->make(Cache::class)->put(self::CACHE_KEY, ['source' => $key, 'at' => now()->getTimestamp()], now()->addDays(self::REMEMBERED_DAYS));
        } catch (Throwable) {
            // Nothing else can be done here
        }
    }

    private function tell(?string $key): void
    {
        try {
            ($this->listener ?? static fn (?string $key): null => null)($key);
        } catch (Throwable $exception) {
            // The reading goes on: this only helps when it does not end
            Log::warning('Which personal data source is being read could not be written down.', ['key' => $key, 'exception' => $exception::class]);
        }
    }

    private function listenToTheEnd(): void
    {
        self::$last = WeakReference::create($this);

        if (self::$listening) {
            return;
        }

        self::$listening = true;
        register_shutdown_function(static function (): void {
            $watch = self::$last?->get();

            if ($watch?->reading !== null) {
                $watch->makeRoomToSayIt();
                $watch->ended();
            }
        });
    }

    /**
     * Some memory, and no transaction: an erasure, or its preview, dies inside its own, lost with the process.
     * With the cache in the same database, what is noted would be lost with it.
     */
    private function makeRoomToSayIt(): void
    {
        $limit = ini_parse_quantity(ini_get('memory_limit'));

        if ($limit > 0) {
            ini_set('memory_limit', (string) ($limit + self::ROOM_TO_FINISH));
        }

        try {
            if (DB::transactionLevel() > 0) {
                DB::rollBack(0);
            }
        } catch (Throwable) {
            // The log still says it
        }
    }
}
