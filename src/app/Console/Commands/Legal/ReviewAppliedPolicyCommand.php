<?php

declare(strict_types=1);

namespace App\Console\Commands\Legal;

use App\Application\Legal\Services\AppliedPolicyReviewInterface;
use App\Domain\Legal\Enums\PolicyReviewOutcome;
use Illuminate\Console\Command;

/**
 * Checks whether the applied privacy policy still fits the site and notes what changed, for the panel to tell
 * (core#1287). The page goes on showing what was applied.
 */
final class ReviewAppliedPolicyCommand extends Command
{
    protected $signature = 'privacy-policy:review';

    protected $description = 'Check whether the applied privacy policy still fits what the site does (changes nothing of the page)';

    public function handle(AppliedPolicyReviewInterface $review): int
    {
        $outcome = $review->check();

        if ($outcome === PolicyReviewOutcome::Unknown) {
            $this->error('It could not be checked.');

            return self::FAILURE;
        }

        $this->info(match ($outcome) {
            PolicyReviewOutcome::NotInUse => 'The site does not use an assembled policy.',
            PolicyReviewOutcome::Outdated => 'The policy changed meanwhile.',
            default => 'Changes: '.count($review->status()->changes),
        });

        return self::SUCCESS;
    }
}
