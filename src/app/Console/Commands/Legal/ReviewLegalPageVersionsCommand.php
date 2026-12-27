<?php

declare(strict_types=1);

namespace App\Console\Commands\Legal;

use App\Application\Legal\Services\LegalPageVersionsInterface;
use App\Domain\Legal\Exceptions\LegalHistoryNotWritableException;
use App\Infrastructure\Services\LegalPageService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Compares what each legal page shows today with its last version and keeps a new one, with no author, when
 * it changed by a way nobody saved: a retention period, the analytics tool, a module, a command that moves
 * images or converts content (core#1286). A page with no version gets its text as the first one. Without
 * changes it writes nothing.
 */
final class ReviewLegalPageVersionsCommand extends Command
{
    protected $signature = 'legal-pages:review-versions';

    protected $description = 'Keep a version of each legal page that shows something other than its last version';

    public function handle(LegalPageVersionsInterface $versions): int
    {
        $written = 0;
        $failed = [];

        foreach (array_keys(LegalPageService::LEGAL_PAGES) as $slug) {
            try {
                if ($versions->reviewCurrent($slug)) {
                    $written++;
                }
            } catch (Throwable $exception) {
                // Nothing is written for a page that cannot be reviewed tonight, and the next night tries again. Only
                // the page, the class and a fixed reason: never the message, which may carry what was being read
                $failed[] = $slug;
                Log::warning('A legal page could not be reviewed', [
                    'page' => $slug,
                    'exception' => $exception::class,
                    'reason' => $exception instanceof LegalHistoryNotWritableException ? $exception->reason : 'failed',
                ]);
            }
        }

        $this->info('Versions written: '.$written);

        if ($failed !== []) {
            $this->error('Could not be reviewed: '.implode(', ', $failed));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
