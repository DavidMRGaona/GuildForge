<?php

declare(strict_types=1);

namespace App\Console\Commands\Legal;

use App\Application\Legal\DTOs\LegalPageSnapshotDTO;
use App\Application\Legal\Services\LegalPageVersionsInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Infrastructure\Services\LegalPageService;
use Illuminate\Console\Command;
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

    public function handle(LegalPageVersionsInterface $versions, SettingsServiceInterface $settings): int
    {
        $written = 0;
        $failed = [];

        foreach (LegalPageService::LEGAL_PAGES as $slug => $page) {
            try {
                $current = new LegalPageSnapshotDTO(
                    (string) $settings->getStored($page['prefix'].'content', ''),
                    in_array((string) $settings->getStored($page['prefix'].'published', ''), ['1', 'true'], true),
                );

                if ($versions->reviewCurrent($slug, $current)) {
                    $written++;
                }
            } catch (Throwable) {
                $failed[] = $slug;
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
