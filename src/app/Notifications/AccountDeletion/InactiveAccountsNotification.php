<?php

declare(strict_types=1);

namespace App\Notifications\AccountDeletion;

use App\Application\Services\TimezoneServiceInterface;
use App\Filament\Resources\UserResource;
use DateTimeImmutable;

/**
 * What one daily run over the accounts nobody uses did (core#1060): one notice for all of them, with a line
 * for each thing there is to say.
 */
final class InactiveAccountsNotification extends AccountDeletionsNotification
{
    /** Its lines about modules are the ones of any account about to leave data in them */
    private const string MODULES = 'account_deletion.notices.modules_to_be_left_out.';

    /**
     * @param  string|null  $firstDue  ISO 8601 instant the data of the first one deactivated goes; null with none
     * @param  list<string>  $inactiveModules  as the panel names them
     * @param  list<string>  $undeclaredModules  as the panel names them
     * @param  list<string>  $uninstalledModules  as the panel named them
     * @param  int  $failed  could not be deactivated
     * @param  list<string>  $sources  personal data sources (or modules) that stopped them; empty when it was something else
     * @param  int  $unreachable  their warning did not arrive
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
    ) {}

    protected function type(): string
    {
        return 'inactive_accounts';
    }

    protected function accounts(): int
    {
        return $this->deactivated + $this->failed + $this->unreachable;
    }

    protected function values(): array
    {
        return [];
    }

    protected function facts(): array
    {
        $date = $this->firstDue === null ? '' : app(TimezoneServiceInterface::class)->format(new DateTimeImmutable($this->firstDue), 'd/m/Y');

        return [
            ...($this->deactivated === 0 ? [] : [$this->line('deactivated', $this->deactivated, ['date' => $date])]),
            ...$this->aboutModules(''),
            ...($this->failed === 0 ? [] : [$this->line($this->sources === [] ? 'failed' : 'failed_sources', $this->failed, ['sources' => implode(', ', $this->sources)])]),
            ...($this->unreachable === 0 ? [] : [$this->line('unreachable', $this->unreachable)]),
        ];
    }

    protected function whatToDo(): array
    {
        return [
            ...($this->deactivated === 0 ? [] : [$this->line('deactivated_what_to_do', $this->deactivated)]),
            ...$this->aboutModules('_what_to_do'),
            ...($this->failed === 0 ? [] : [$this->line($this->sources === [] ? 'failed_what_to_do' : 'failed_sources_what_to_do', $this->failed)]),
            ...($this->unreachable === 0 ? [] : [$this->line('unreachable_what_to_do', $this->unreachable)]),
        ];
    }

    protected function action(): string
    {
        return $this->isAboutModules() ? parent::action() : 'account_deletion.notices.users_action';
    }

    protected function path(): string
    {
        return $this->isAboutModules() ? parent::path() : UserResource::getUrl(isAbsolute: false);
    }

    private function isAboutModules(): bool
    {
        return $this->sources !== [] || $this->aboutModules('') !== [];
    }

    /**
     * @return list<string>
     */
    private function aboutModules(string $suffix): array
    {
        $lines = [];

        foreach (['inactive' => $this->inactiveModules, 'uninstalled' => $this->uninstalledModules, 'undeclared' => $this->undeclaredModules] as $kind => $modules) {
            if ($modules !== []) {
                $lines[] = (string) __(self::MODULES.$kind.$suffix, [$kind => implode(', ', $modules)]);
            }
        }

        return $lines;
    }

    /**
     * @param  array<string, string>  $values
     */
    private function line(string $key, int $count, array $values = []): string
    {
        return trans_choice('account_deletion.notices.'.$this->type().'.'.$key, $count, ['count' => $count, ...$values]);
    }
}
