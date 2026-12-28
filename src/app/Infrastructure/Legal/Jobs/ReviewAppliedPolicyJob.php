<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Jobs;

use App\Application\Legal\Services\AppliedPolicyReviewInterface;
use App\Domain\Legal\Enums\PolicyReviewOutcome;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Checks whether the applied privacy policy still fits the site (core#1287), a moment after something changed or, for
 * what may pass, once more later. One at a time of each kind waits in the queue, so several changes together are one
 * check, and it is free again when it starts: a change that comes while it runs asks for another one.
 */
final class ReviewAppliedPolicyJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public const int AFTER_A_CHANGE_SECONDS = 60;

    public const int SECOND_LOOK_SECONDS = 900;

    private const int TRY_AGAIN_SECONDS = 120;

    private static bool $asking = false;

    public int $tries = 3;

    /** The lock goes by itself should the job be lost */
    public int $uniqueFor = 3600;

    public function __construct(public readonly bool $secondLook = false)
    {
        $this->delay = $secondLook ? self::SECOND_LOOK_SECONDS : self::AFTER_A_CHANGE_SECONDS;
    }

    /**
     * Never fails whoever changed something: the daily check comes all the same. The whole of it after the commit, not
     * only the job: taking the lock that makes it unique, when somebody has it, can abort the caller's transaction.
     */
    public static function ask(bool $secondLook = false): void
    {
        DB::afterCommit(static function () use ($secondLook): void {
            // With a queue that runs jobs at once there is no later to wait for, and each would ask for the next
            if (self::$asking) {
                return;
            }

            self::$asking = true;

            try {
                self::dispatch($secondLook);
            } catch (Throwable $exception) {
                Log::warning('A check of the applied privacy policy could not be queued', ['exception' => $exception::class]);
            } finally {
                self::$asking = false;
            }
        });
    }

    /**
     * Apart, or a change made while the second look waits would wait as long.
     */
    public function uniqueId(): string
    {
        return $this->secondLook ? 'second-look' : 'change';
    }

    public function handle(AppliedPolicyReviewInterface $review): void
    {
        if ($review->check() === PolicyReviewOutcome::Unknown && $this->attempts() < $this->tries) {
            $this->release(self::TRY_AGAIN_SECONDS);
        }
    }
}
