<?php

declare(strict_types=1);

namespace App\Console\Commands\Legal;

use App\Application\Legal\Services\PolicyPiecesKeeperInterface;
use App\Application\Legal\Services\PolicyPiecesKeepRunnerInterface;
use Illuminate\Console\Command;

/**
 * Keeps what the installed modules say in the privacy policy, for when their code is not there to say it
 * (core#1288). With a module it asks that one, here. Without, the daily review, it starts a process for each,
 * so one whose code ends its process never leaves the others without their copy.
 */
final class KeepPolicyPiecesCommand extends Command
{
    protected $signature = 'privacy-policy:keep-pieces {module? : Only this module, and say what came of it}';

    protected $description = 'Keep what the installed modules say in the privacy policy, for when they are turned off or uninstalled';

    public function handle(PolicyPiecesKeeperInterface $keeper, PolicyPiecesKeepRunnerInterface $runner): int
    {
        $module = $this->argument('module');

        if (is_string($module)) {
            $review = $keeper->review($module);
            $this->line("{$module}: {$review->outcome->value}".($review->reason === null ? '' : " ({$review->reason})"));

            return self::SUCCESS;
        }

        $modules = $keeper->modules();
        $failed = array_values(array_filter($modules, static fn (string $name): bool => ! $runner->keep($name)));

        $this->info('Modules asked: '.count($modules));

        if ($failed !== []) {
            $this->error('Could not be asked: '.implode(', ', $failed));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
