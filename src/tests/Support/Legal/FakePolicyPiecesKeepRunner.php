<?php

declare(strict_types=1);

namespace Tests\Support\Legal;

use App\Application\Legal\Services\PolicyPiecesKeepRunnerInterface;
use Closure;

/**
 * Bound for every test by Tests\TestCase: the real runner starts a PHP process, which would not see the
 * test database and would slow down every test that enables a module. With `$keep` it does that instead.
 */
final class FakePolicyPiecesKeepRunner implements PolicyPiecesKeepRunnerInterface
{
    /** @var list<string> */
    public array $modules = [];

    /**
     * @param  (Closure(string): bool)|null  $keep
     */
    public function __construct(private readonly ?Closure $keep = null) {}

    public function keep(string $module): bool
    {
        $this->modules[] = $module;

        return ! $this->keep instanceof Closure || ($this->keep)($module);
    }
}
