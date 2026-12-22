<?php

declare(strict_types=1);

namespace App\Notifications\AccountDeletion;

/**
 * Accounts were anonymized while installed modules were not running (core#1057): those modules still
 * keep their data.
 */
final class ModulesLeftOutNotification extends AccountDeletionsNotification
{
    /**
     * @param  list<string>  $modules  as the panel names them
     */
    public function __construct(
        public readonly int $accounts,
        public readonly array $modules,
    ) {}

    protected function type(): string
    {
        return 'modules_left_out';
    }

    protected function accounts(): int
    {
        return $this->accounts;
    }

    protected function values(): array
    {
        return ['modules' => implode(', ', $this->modules)];
    }
}
