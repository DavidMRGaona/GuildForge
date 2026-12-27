<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Policy;

use App\Application\Legal\DTOs\PolicyAssemblyDTO;
use App\Application\Legal\Services\PolicyAssemblyRunnerInterface;
use App\Infrastructure\Updates\Services\ProcessModulePostUpdateRunner;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Throwable;

final readonly class ProcessPolicyAssemblyRunner implements PolicyAssemblyRunnerInterface
{
    /** Somebody is waiting for it in the panel: with what goes before and after, well below the 60 seconds of a web request */
    public const int TIMEOUT_SECONDS = 30;

    /** A policy takes about 50 KB. A module may print anything before it, and all of it is kept in memory */
    public const int MAX_OUTPUT_BYTES = 2_000_000;

    /**
     * @param  list<string>|null  $command  what to run, for the tests
     */
    public function __construct(
        private ?array $command = null,
        private int $timeoutSeconds = self::TIMEOUT_SECONDS,
    ) {}

    public function assemble(): ?PolicyAssemblyDTO
    {
        $process = null;

        try {
            $output = '';
            $tooMuch = false;
            // `quietly`: the process keeps no copy of its own of what it prints
            $process = Process::path(base_path())
                ->timeout($this->timeoutSeconds)
                ->quietly()
                ->start(
                    $this->command ?? [ProcessModulePostUpdateRunner::phpBinary(), base_path('artisan'), 'privacy-policy:assemble', '--no-interaction'],
                    function (string $type, string $printed) use (&$output, &$tooMuch): void {
                        // Asked again for what is left while it is being stopped
                        if ($type !== 'out' || $tooMuch) {
                            return;
                        }

                        if (strlen($output) + strlen($printed) > self::MAX_OUTPUT_BYTES) {
                            $tooMuch = true;

                            throw new RuntimeException('Too much output.');
                        }

                        $output .= $printed;
                    },
                );
            $result = $process->wait();

            $assembly = $result->successful() ? PolicyAssemblyOutput::fromOutput($output) : null;

            if ($assembly instanceof PolicyAssemblyDTO) {
                return $assembly;
            }

            // Never the output: a module's code may print anything there
            Log::warning('The privacy policy could not be assembled', ['exit_code' => $result->exitCode()]);
        } catch (Throwable $exception) {
            Log::warning('The privacy policy could not be assembled', ['exception' => $exception::class]);
        } finally {
            // Still there when it printed too much or ran out of time
            if ($process?->running() === true) {
                $process->stop(0);
            }
        }

        return null;
    }
}
