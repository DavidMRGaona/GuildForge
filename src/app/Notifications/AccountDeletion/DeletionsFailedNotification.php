<?php

declare(strict_types=1);

namespace App\Notifications\AccountDeletion;

/**
 * Accounts whose day came could not be anonymized (core#1057). Sent by every daily run while it lasts:
 * they were promised that day.
 */
final class DeletionsFailedNotification extends AccountDeletionsNotification
{
    /**
     * @param  list<string>  $sources  personal data sources (or modules) that failed; empty when it was something else
     */
    public function __construct(
        public readonly int $accounts,
        public readonly array $sources,
    ) {}

    protected function type(): string
    {
        return $this->sources === [] ? 'failed' : 'failed_sources';
    }

    protected function accounts(): int
    {
        return $this->accounts;
    }

    protected function values(): array
    {
        return ['sources' => implode(', ', $this->sources)];
    }
}
