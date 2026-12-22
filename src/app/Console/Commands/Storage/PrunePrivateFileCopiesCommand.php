<?php

declare(strict_types=1);

namespace App\Console\Commands\Storage;

use App\Infrastructure\PrivateFiles\PrivateUploadCopies;
use Illuminate\Console\Command;
use Psr\Log\LoggerInterface;

/**
 * Deletes the temporary copies the private file store left behind, when its process was killed or could not
 * clean up (core#1148): they hold private documents and nothing else removes them. The scheduler runs it
 * hourly, a process of its own: it sees the copies where it shares the temporary folder with the processes
 * that upload, as in the single production container, not where it has a container of its own.
 */
final class PrunePrivateFileCopiesCommand extends Command
{
    /** No upload takes this long, so an older copy is nobody's */
    private const int MAX_AGE_MINUTES = 60;

    protected $signature = 'private-files:prune-copies';

    protected $description = 'Delete temporary copies of private files left behind by a killed process';

    public function handle(PrivateUploadCopies $copies, LoggerInterface $logger): int
    {
        $result = $copies->prune(now()->subMinutes(self::MAX_AGE_MINUTES)->getTimestamp());

        if ($result === null) {
            $logger->error('[PrivateFiles] Leftover copies not pruned: the temporary folder could not be listed.');
            $this->error('Leftover copies were not pruned; see the log.');

            return self::FAILURE;
        }

        if ($result['failed'] > 0) {
            $logger->error('[PrivateFiles] Some leftover copies of private files could not be deleted.', [
                'failed' => $result['failed'],
            ]);
        }

        $this->info("Deleted {$result['deleted']} leftover copies; {$result['failed']} could not be deleted.");

        return $result['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
