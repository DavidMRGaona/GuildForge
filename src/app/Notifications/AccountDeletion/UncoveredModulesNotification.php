<?php

declare(strict_types=1);

namespace App\Notifications\AccountDeletion;

/**
 * Modules an erasure does not cover (core#1057): those not running and those uninstalled leaving their data
 * (core#1070) keep it, and those that do not say what they keep (core#1083) may keep some. One notice with a line for each, since each is
 * put right in its own way.
 */
abstract class UncoveredModulesNotification extends AccountDeletionsNotification
{
    /**
     * @param  list<string>  $inactiveModules  as the panel names them
     * @param  list<string>  $undeclaredModules  as the panel names them
     * @param  list<string>  $uninstalledModules  as the panel named them
     */
    public function __construct(
        public readonly int $accounts,
        public readonly array $inactiveModules,
        public readonly array $undeclaredModules,
        public readonly array $uninstalledModules,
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
            'uninstalled' => implode(', ', $this->uninstalledModules),
        ];
    }

    protected function facts(): array
    {
        return [
            $this->text('body'),
            ...($this->inactiveModules === [] ? [] : [$this->text('inactive')]),
            ...($this->uninstalledModules === [] ? [] : [$this->text('uninstalled')]),
            ...($this->undeclaredModules === [] ? [] : [$this->text('undeclared')]),
        ];
    }

    protected function whatToDo(): array
    {
        return [
            ...($this->inactiveModules === [] ? [] : [$this->text('inactive_what_to_do')]),
            ...($this->uninstalledModules === [] ? [] : [$this->text('uninstalled_what_to_do')]),
            ...($this->undeclaredModules === [] ? [] : [$this->text('undeclared_what_to_do')]),
        ];
    }
}
