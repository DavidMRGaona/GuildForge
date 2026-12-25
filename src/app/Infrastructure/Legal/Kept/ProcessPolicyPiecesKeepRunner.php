<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Kept;

use App\Application\Legal\Services\PolicyPiecesKeepRunnerInterface;
use App\Infrastructure\Updates\Services\ProcessModulePostUpdateRunner;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Throwable;

final class ProcessPolicyPiecesKeepRunner implements PolicyPiecesKeepRunnerInterface
{
    private const int TIMEOUT_SECONDS = 120;

    public function keep(string $module): bool
    {
        try {
            $result = Process::path(base_path())
                ->timeout(self::TIMEOUT_SECONDS)
                ->run([ProcessModulePostUpdateRunner::phpBinary(), base_path('artisan'), 'privacy-policy:keep-pieces', $module, '--no-interaction']);

            if ($result->successful()) {
                return true;
            }

            Log::warning('Could not keep what a module says in the privacy policy', ['module' => $module, 'exit_code' => $result->exitCode()]);
        } catch (Throwable $exception) {
            Log::warning('Could not keep what a module says in the privacy policy', ['module' => $module, 'exception' => $exception::class]);
        }

        return false;
    }
}
