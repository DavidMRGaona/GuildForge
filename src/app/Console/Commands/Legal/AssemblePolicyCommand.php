<?php

declare(strict_types=1);

namespace App\Console\Commands\Legal;

use App\Application\Legal\Services\PrivacyPolicyAssemblerInterface;
use App\Infrastructure\Legal\Policy\PolicyAssemblyOutput;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Puts the privacy policy together and prints it as one line of JSON, for the process that asked
 * (PolicyAssemblyRunnerInterface, core#1286). It saves nothing.
 */
final class AssemblePolicyCommand extends Command
{
    protected $signature = 'privacy-policy:assemble';

    protected $description = 'Print the privacy policy this site would have now, put together from its modules (JSON, saves nothing)';

    public function handle(PrivacyPolicyAssemblerInterface $assembler): int
    {
        // On a line of its own, whatever a module printed before, and raw: the text holds tags the console would read
        $this->output->write("\n".PolicyAssemblyOutput::toLine($assembler->assemble())."\n", false, OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }
}
