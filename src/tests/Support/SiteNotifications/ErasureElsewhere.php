<?php

declare(strict_types=1);

namespace Tests\Support\SiteNotifications;

use App\Domain\PersonalData\ValueObjects\PersonReference;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Guests of ExampleGuestSource erased by another process, in one transaction: the first one at once, and
 * the rest, and the commit, only when somebody waits for it. So a test sees what happens to whoever
 * waits, with no pause to guess. PostgreSQL only, and the guests must be committed.
 */
final readonly class ErasureElsewhere
{
    private const string SCRIPT = <<<'PHP'
        $pdo = new PDO(getenv('ERASURE_DSN'), getenv('ERASURE_USER'), getenv('ERASURE_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->beginTransaction();
        $erase = $pdo->prepare("update example_guests set name = 'Invitado/a', anonymized_at = now() where id = ?");
        $guests = explode(',', getenv('ERASURE_GUESTS'));
        $erase->execute([array_shift($guests)]);
        echo 'held';
        $until = microtime(true) + 10;
        while ((int) $pdo->query('select count(*) from pg_locks where not granted and pg_backend_pid() = any(pg_blocking_pids(pid))')->fetchColumn() === 0) {
            if (microtime(true) > $until) {
                fwrite(STDERR, 'Nobody waited for the erasure.');
                exit(1);
            }
            usleep(10_000);
        }
        foreach ($guests as $guest) {
            $erase->execute([$guest]);
        }
        $pdo->commit();
        PHP;

    private function __construct(private Process $process) {}

    /** Back once it holds the first of them */
    public static function start(PersonReference ...$guests): self
    {
        $config = DB::connection()->getConfig();
        $process = new Process([PHP_BINARY, '-r', self::SCRIPT], env: [
            'ERASURE_DSN' => sprintf('pgsql:host=%s;port=%s;dbname=%s', $config['host'], $config['port'], $config['database']),
            'ERASURE_USER' => $config['username'],
            'ERASURE_PASSWORD' => $config['password'],
            'ERASURE_GUESTS' => implode(',', array_map(static fn (PersonReference $guest): ?string => $guest->id(), $guests)),
        ], timeout: 30);
        $process->start();

        if (! $process->waitUntil(static fn (string $type, string $output): bool => $output === 'held')) {
            throw new RuntimeException('The erasure could not begin: '.$process->getErrorOutput());
        }

        return new self($process);
    }

    /**
     * @return string what went wrong, empty when it was committed
     */
    public function end(): string
    {
        return $this->process->wait() === 0 ? '' : $this->process->getErrorOutput().$this->process->getOutput();
    }
}
