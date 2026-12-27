<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Policy;

use App\Application\Legal\DTOs\PolicyAssemblyAnswerDTO;
use App\Application\Legal\DTOs\PolicyAssemblyDTO;
use App\Application\Legal\Services\PolicyAssemblyRunnerInterface;
use App\Application\Legal\Services\SharedPolicyAssemblyInterface;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One lock and the last answer, in the cache. The policy is the same for everybody and has nothing personal: its labels
 * are not filled in.
 */
final readonly class SharedPolicyAssembly implements SharedPolicyAssemblyInterface
{
    /** An answer this recent is still what would come out now */
    public const int REUSE_SECONDS = 10;

    /** How long an answer can be found by its fingerprint */
    private const int KEEP_SECONDS = 600;

    /** Longer than its process can take, so a request that dies never leaves the site without a policy for long */
    private const int LOCK_SECONDS = ProcessPolicyAssemblyRunner::TIMEOUT_SECONDS + 10;

    private const string LOCK = 'legal_policy_assembly:lock';

    private const string LAST = 'legal_policy_assembly:last';

    /** When something it is made of changed for the last time */
    private const string CHANGED = 'legal_policy_assembly:changed';

    private const string KEPT = 'legal_policy_assembly:kept:';

    public function __construct(private PolicyAssemblyRunnerInterface $runner) {}

    public function get(bool $again = false, int $waitSeconds = 0): PolicyAssemblyAnswerDTO
    {
        try {
            $since = $again ? $this->now() : $this->now() - self::REUSE_SECONDS;
            $last = $this->last($since);

            if ($last instanceof PolicyAssemblyAnswerDTO) {
                return $last;
            }

            $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);

            if ($waitSeconds > 0) {
                $lock->block($waitSeconds);
            } elseif (! $lock->get()) {
                return PolicyAssemblyAnswerDTO::busy();
            }

            try {
                // Whoever had the lock may have just answered
                return $this->last($since) ?? $this->assemble();
            } finally {
                $lock->release();
            }
        } catch (LockTimeoutException) {
            return PolicyAssemblyAnswerDTO::busy();
        } catch (Throwable $exception) {
            // Without the cache nobody knows whether another one is running
            Log::warning('The privacy policy could not be assembled', ['exception' => $exception::class]);

            return PolicyAssemblyAnswerDTO::done(null);
        }
    }

    public function forget(): void
    {
        try {
            // A moment and not a deletion: one that is running now would come back with what there was before
            Cache::put(self::CHANGED, $this->now(), self::KEEP_SECONDS);
        } catch (Throwable $exception) {
            Log::warning('The last assembled privacy policy could not be forgotten', ['exception' => $exception::class]);
        }
    }

    public function find(string $fingerprint): ?PolicyAssemblyDTO
    {
        try {
            $line = Cache::get(self::KEPT.hash('sha256', $fingerprint));
        } catch (Throwable $exception) {
            Log::warning('An assembled privacy policy could not be read back', ['exception' => $exception::class]);

            return null;
        }

        return is_string($line) ? PolicyAssemblyOutput::fromOutput($line) : null;
    }

    private function assemble(): PolicyAssemblyAnswerDTO
    {
        $from = $this->now();
        $assembly = $this->runner->assemble();
        $line = $assembly instanceof PolicyAssemblyDTO ? PolicyAssemblyOutput::toLine($assembly) : null;

        if ($assembly instanceof PolicyAssemblyDTO) {
            Cache::put(self::KEPT.hash('sha256', $assembly->fingerprint()), $line, self::KEEP_SECONDS);
        }

        Cache::put(self::LAST, ['from' => $from, 'at' => $this->now(), 'line' => $line], self::KEEP_SECONDS);

        return PolicyAssemblyAnswerDTO::done($assembly);
    }

    /**
     * The last answer, when it is from that moment on and nothing changed since it began.
     */
    private function last(float $since): ?PolicyAssemblyAnswerDTO
    {
        $last = Cache::get(self::LAST);

        if (! is_array($last) || ! is_float($last['at'] ?? null) || $last['at'] < $since) {
            return null;
        }

        $changed = Cache::get(self::CHANGED);

        if (is_float($changed) && ($last['from'] ?? 0) <= $changed) {
            return null;
        }

        $line = $last['line'] ?? null;

        return PolicyAssemblyAnswerDTO::done(is_string($line) ? PolicyAssemblyOutput::fromOutput($line) : null);
    }

    private function now(): float
    {
        return now()->getPreciseTimestamp(3) / 1000;
    }
}
