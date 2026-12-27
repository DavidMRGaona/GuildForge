<?php

declare(strict_types=1);

namespace Tests\Feature\Legal;

use App\Application\Legal\DTOs\PolicyAssemblyDTO;
use App\Infrastructure\Legal\Policy\PolicyAssemblyOutput;
use App\Infrastructure\Legal\Policy\ProcessPolicyAssemblyRunner;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * The process that puts the policy together, with real processes: what it prints, how much and for how long (core#1286).
 */
final class ProcessPolicyAssemblyRunnerTest extends TestCase
{
    private function assembleWith(string $code, int $seconds = 20): ?PolicyAssemblyDTO
    {
        return (new ProcessPolicyAssemblyRunner([PHP_BINARY, '-d', 'memory_limit=256M', '-r', $code], $seconds))->assemble();
    }

    private function printing(string $before = ''): string
    {
        return $before.'echo "\n", '.var_export(PolicyAssemblyOutput::toLine(new PolicyAssemblyDTO('<p>Montada ñ</p>', [], [], [])), true).', "\n";';
    }

    public function test_it_takes_the_policy_among_whatever_a_module_prints(): void
    {
        $assembly = $this->assembleWith($this->printing('echo str_repeat("x", 500000); fwrite(STDERR, "warning");'));

        $this->assertSame('<p>Montada ñ</p>', $assembly?->html);
    }

    public function test_too_much_output_is_no_policy_and_does_not_fill_the_memory(): void
    {
        $log = Log::spy();
        $before = memory_get_usage();
        memory_reset_peak_usage();

        $this->assertNull($this->assembleWith($this->printing('for ($i = 0; $i < 40; $i++) { echo str_repeat("x", 1000000); }')));

        $this->assertLessThan(20_000_000, memory_get_peak_usage() - $before);
        $log->shouldHaveReceived('warning')->once();
    }

    public function test_one_that_never_ends_is_stopped(): void
    {
        $started = microtime(true);

        $this->assertNull($this->assembleWith('sleep(30);', 1));

        $this->assertLessThan(10, microtime(true) - $started);
    }

    public function test_one_that_ends_badly_is_no_policy_whatever_it_printed(): void
    {
        $this->assertNull($this->assembleWith($this->printing().' exit(1);'));
    }

    public function test_it_runs_the_command_of_the_site(): void
    {
        Process::fake(['*' => Process::result(PolicyAssemblyOutput::toLine(new PolicyAssemblyDTO('<p>Montada</p>', [], [], [])))]);

        $this->assertSame('<p>Montada</p>', (new ProcessPolicyAssemblyRunner)->assemble()?->html);
        Process::assertRan(static fn ($process): bool => in_array('privacy-policy:assemble', (array) $process->command, true));
    }
}
