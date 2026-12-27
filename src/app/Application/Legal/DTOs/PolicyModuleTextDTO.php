<?php

declare(strict_types=1);

namespace App\Application\Legal\DTOs;

use App\Domain\Legal\Enums\PolicyTextOrigin;

/**
 * A module with something to say in the assembled privacy policy (core#1286): where its text comes from, of which
 * version it is and a fingerprint of what it says, never the text. Kept with the applied policy, so that what
 * changed since can be told module by module (core#1287).
 */
final readonly class PolicyModuleTextDTO
{
    /**
     * @param  string|null  $version  the version that says it: the installed one, or the copy's. Null when it cannot be told
     * @param  string  $fingerprint  of its pieces, the same for the same words whatever says them
     */
    public function __construct(
        public string $module,
        public PolicyTextOrigin $origin,
        public ?string $version,
        public string $fingerprint,
    ) {}
}
