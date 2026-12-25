<?php

declare(strict_types=1);

namespace App\Application\Legal\DTOs;

use App\Domain\Legal\Enums\PolicyGapReason;

/**
 * A module whose own text is not in the assembled privacy policy (core#1285), and why. Never carries a
 * text: only the module, a closed reason and, for a module whose pieces were refused, the closed reason of
 * the refusal and the class to blame.
 */
final readonly class PolicyGapDTO
{
    /**
     * @param  string  $module  the module's name, or the name people read for an uninstalled module the core cannot map back
     * @param  bool  $reserveUsed  the core's reserve stands in for the module, so the text says something about it
     * @param  string|null  $cause  for an unreadable module, the closed reason of the refusal
     * @param  string|null  $class  for an unreadable module, the class that failed (`-` when it is the module)
     * @param  bool  $keptTextUsed  the copy kept of what the module said stands in for it (core#1288), from the version in PolicyAssemblyDTO::$keptTextModules
     */
    public function __construct(
        public string $module,
        public PolicyGapReason $reason,
        public bool $reserveUsed,
        public ?string $cause = null,
        public ?string $class = null,
        public bool $keptTextUsed = false,
    ) {}
}
