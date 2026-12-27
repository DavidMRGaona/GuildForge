<?php

declare(strict_types=1);

namespace Tests\Support\Legal;

use App\Application\Legal\DTOs\PolicyAssemblyDTO;
use App\Application\Legal\Services\PolicyAssemblyRunnerInterface;
use App\Application\Legal\Services\PrivacyPolicyAssemblerInterface;
use App\Infrastructure\Legal\Policy\PolicyAssemblyOutput;
use Closure;

/**
 * Bound for every test by Tests\TestCase: the real runner starts a PHP process, which would not see the test database.
 * This one assembles here, and takes the answer through the very line of output the process would print. With
 * `$assemble` it answers that instead (null: the process failed).
 */
final class InProcessPolicyAssemblyRunner implements PolicyAssemblyRunnerInterface
{
    public int $runs = 0;

    /**
     * @param  (Closure(): ?PolicyAssemblyDTO)|null  $assemble
     */
    public function __construct(private readonly ?Closure $assemble = null) {}

    public function assemble(): ?PolicyAssemblyDTO
    {
        $this->runs++;
        $assembly = $this->assemble instanceof Closure ? ($this->assemble)() : app(PrivacyPolicyAssemblerInterface::class)->assemble();

        return $assembly instanceof PolicyAssemblyDTO ? PolicyAssemblyOutput::fromOutput('something a module prints'."\n".PolicyAssemblyOutput::toLine($assembly)."\n") : null;
    }
}
