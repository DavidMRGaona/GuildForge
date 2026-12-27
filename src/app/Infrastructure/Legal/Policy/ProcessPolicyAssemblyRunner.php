<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Policy;

use App\Application\Legal\DTOs\PolicyAssemblyDTO;
use App\Application\Legal\Services\PolicyAssemblyRunnerInterface;
use App\Infrastructure\Updates\Services\ProcessModulePostUpdateRunner;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Throwable;

final class ProcessPolicyAssemblyRunner implements PolicyAssemblyRunnerInterface
{
    /** Below the 60 seconds a web request has: somebody is waiting for it in the panel */
    private const int TIMEOUT_SECONDS = 40;

    public function assemble(): ?PolicyAssemblyDTO
    {
        try {
            $result = Process::path(base_path())
                ->timeout(self::TIMEOUT_SECONDS)
                ->run([ProcessModulePostUpdateRunner::phpBinary(), base_path('artisan'), 'privacy-policy:assemble', '--no-interaction']);

            $assembly = $result->successful() ? PolicyAssemblyOutput::fromOutput($result->output()) : null;

            if ($assembly instanceof PolicyAssemblyDTO) {
                return $assembly;
            }

            // Never the output: a module's code may print anything there
            Log::warning('The privacy policy could not be assembled', ['exit_code' => $result->exitCode()]);
        } catch (Throwable $exception) {
            Log::warning('The privacy policy could not be assembled', ['exception' => $exception::class]);
        }

        return null;
    }
}
