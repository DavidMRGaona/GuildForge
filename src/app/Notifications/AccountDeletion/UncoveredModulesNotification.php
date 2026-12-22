<?php

declare(strict_types=1);

namespace App\Notifications\AccountDeletion;

/**
 * Installed modules an erasure does not cover (core#1057, core#1083): those not running keep their data,
 * and those that do not say what they keep may keep some. One notice with a line for each, since each is
 * put right in its own way.
 */
abstract class UncoveredModulesNotification extends AccountDeletionsNotification
{
    /**
     * @param  list<string>  $inactiveModules  as the panel names them
     * @param  list<string>  $undeclaredModules  as the panel names them
     */
    public function __construct(
        public readonly int $accounts,
        public readonly array $inactiveModules,
        public readonly array $undeclaredModules,
    ) {}

    protected function accounts(): int
    {
        return $this->accounts;
    }

    protected function values(): array
    {
        return [
            'inactive' => implode(', ', $this->inactiveModules),
            'undeclared' => implode(', ', $this->undeclaredModules),
        ];
    }

    protected function facts(): array
    {
        return [
            $this->text('body'),
            ...($this->inactiveModules === [] ? [] : [$this->text('inactive')]),
            ...($this->undeclaredModules === [] ? [] : [$this->text('undeclared')]),
        ];
    }

    protected function whatToDo(): array
    {
        return [
            ...($this->inactiveModules === [] ? [] : [$this->text('inactive_what_to_do')]),
            ...($this->undeclaredModules === [] ? [] : [$this->text('undeclared_what_to_do')]),
        ];
    }
}
