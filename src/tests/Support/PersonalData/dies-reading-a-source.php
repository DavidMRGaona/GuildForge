<?php

declare(strict_types=1);

use App\Infrastructure\PersonalData\SourceReadingWatch;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

/**
 * Run by SourceReadingWatchTest in a process of its own (core#1093): it reads a source that never fits
 * in memory, inside a transaction as an erasure does, and leaves in the file of its first argument what
 * the site would remember of it.
 */
require __DIR__.'/../../../vendor/autoload.php';

$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$app->instance(Cache::class, new class((string) $_SERVER['argv'][1]) extends Repository
{
    public function __construct(private readonly string $path)
    {
        parent::__construct(new ArrayStore);
    }

    /**
     * @param  string  $key
     * @param  array{source: string}  $value
     */
    public function put($key, $value, $ttl = null): bool
    {
        // Inside a transaction that nobody will commit, the site would remember nothing
        return DB::transactionLevel() === 0 && file_put_contents($this->path, $value['source']) !== false;
    }
});

DB::transaction(static fn () => $app->make(SourceReadingWatch::class)->during('core.endless', static function (): void {
    $kept = [];

    for (; ;) {
        $kept[] = random_bytes(65_536);
    }
}));
