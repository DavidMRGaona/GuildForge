<?php

declare(strict_types=1);

namespace App\Notifications\AccountDeletion;

use App\Application\AccountDeletion\DTOs\ModulesLeftOutDTO;
use App\Application\Services\TimezoneServiceInterface;
use DateTimeImmutable;

/**
 * What one daily run over the accounts nobody uses did (core#1060): one notice for all of them, with a line
 * for each thing there is to say.
 */
final class InactiveAccountsNotification extends AccountsRunNotification
{
    /**
     * @param  string|null  $firstDue  ISO 8601 instant the data of the first one deactivated goes; null with none
     * @param  list<string>  $inactiveModules  as the panel names them
     * @param  list<string>  $undeclaredModules  as the panel names them
     * @param  list<string>  $uninstalledModules  as the panel named them
     * @param  int  $failed  could not be deactivated
     * @param  list<string>  $sources  personal data sources (or modules) that stopped them; empty when it was something else
     * @param  int  $unreachable  their warning is not known to have arrived
     * @param  int  $unmailed  deactivated without the mail to come back
     */
    public function __construct(
        public readonly int $deactivated,
        public readonly ?string $firstDue,
        public readonly array $inactiveModules,
        public readonly array $undeclaredModules,
        public readonly array $uninstalledModules,
        public readonly int $failed,
        public readonly array $sources,
        public readonly int $unreachable,
        public readonly int $unmailed = 0,
    ) {}

    protected function type(): string
    {
        return 'inactive_accounts';
    }

    protected function accounts(): int
    {
        return $this->deactivated + $this->failed + $this->unreachable;
    }

    protected function factsWithWhatToDo(): array
    {
        $date = $this->firstDue === null ? '' : app(TimezoneServiceInterface::class)->format(new DateTimeImmutable($this->firstDue), 'd/m/Y');
        $failed = $this->sources === [] ? 'failed' : 'failed_sources';

        return [
            ...($this->deactivated === 0 ? [] : [$this->pair('deactivated', $this->deactivated, ['date' => $date])]),
            ...($this->unmailed === 0 ? [] : [$this->pair('unmailed', $this->unmailed)]),
            ...$this->linesOfModules(),
            ...($this->failed === 0 ? [] : [$this->pair($failed, $this->failed, ['sources' => implode(', ', $this->sources)])]),
            ...($this->unreachable === 0 ? [] : [$this->pair('unreachable', $this->unreachable)]),
        ];
    }

    protected function isAboutModules(): bool
    {
        return $this->sources !== [] || $this->linesOfModules() !== [];
    }

    /**
     * @return list<array{string, string}>
     */
    private function linesOfModules(): array
    {
        return $this->aboutModules(self::MODULES_TO_BE_LEFT_OUT, new ModulesLeftOutDTO($this->inactiveModules, $this->undeclaredModules, $this->uninstalledModules));
    }
}
