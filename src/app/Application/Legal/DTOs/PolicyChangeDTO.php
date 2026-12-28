<?php

declare(strict_types=1);

namespace App\Application\Legal\DTOs;

use App\Domain\Legal\Enums\PolicyChangeKind;
use App\Domain\Legal\Enums\PolicyGapReason;

/**
 * One thing the applied privacy policy no longer fits (core#1287). Never carries a text.
 */
final readonly class PolicyChangeDTO
{
    /**
     * @param  string  $fingerprint  of what there is now, so the same change is recognised and a later one is not taken for it
     */
    public function __construct(
        public PolicyChangeKind $kind,
        public string $fingerprint,
        public ?string $module = null,
        public ?PolicyGapReason $reason = null,
    ) {}

    public function key(): string
    {
        return hash('sha256', implode("\n", [$this->kind->value, $this->module, $this->reason?->value, $this->fingerprint]));
    }

    /**
     * It may be over in a moment (a module caught halfway through an update, a reading that failed), so it is told only
     * when it is still so some time later.
     */
    public function mayPass(): bool
    {
        return in_array($this->reason, [PolicyGapReason::Unreadable, PolicyGapReason::NotLoaded, PolicyGapReason::KeptTextUnreadable], true);
    }
}
