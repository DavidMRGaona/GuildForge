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

    protected function values(): array
    {
        return [];
    }

    protected function facts(): array
    {
        return array_column($this->factsWithWhatToDo(), 0);
    }

    protected function whatToDo(): array
    {
        return array_column($this->factsWithWhatToDo(), 1);
    }

    /** They may be several, about different accounts: each with how to put it right next to it */
    protected function mailLines(): array
    {
        return array_merge(...$this->factsWithWhatToDo());
    }

    /**
     * @return list<array{string, string}>
     */
    private function factsWithWhatToDo(): array
    {
        $date = $this->firstDue === null ? '' : app(TimezoneServiceInterface::class)->format(new DateTimeImmutable($this->firstDue), 'd/m/Y');
        $failed = $this->sources === [] ? 'failed' : 'failed_sources';

        return [
            ...($this->deactivated === 0 ? [] : [$this->pair('deactivated', $this->deactivated, ['date' => $date])]),
            ...($this->unmailed === 0 ? [] : [$this->pair('unmailed', $this->unmailed)]),
            ...$this->aboutModules(),
            ...($this->failed === 0 ? [] : [$this->pair($failed, $this->failed, ['sources' => implode(', ', $this->sources)])]),
            ...($this->unreachable === 0 ? [] : [$this->pair('unreachable', $this->unreachable)]),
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
        return $this->sources !== [] || $this->aboutModules() !== [];
    }

    /**
     * @return list<array{string, string}>
     */
    private function aboutModules(): array
    {
        $lines = [];

        foreach (['inactive' => $this->inactiveModules, 'uninstalled' => $this->uninstalledModules, 'undeclared' => $this->undeclaredModules] as $kind => $modules) {
            if ($modules !== []) {
                $lines[] = [
                    (string) __(self::MODULES.$kind, [$kind => implode(', ', $modules)]),
                    (string) __(self::MODULES.$kind.'_what_to_do'),
                ];
            }
        }

        return $lines;
    }

    /**
     * What happened and what to do about it.
     *
     * @param  array<string, string>  $values
     * @return array{string, string}
     */
    private function pair(string $key, int $count, array $values = []): array
    {
        $key = 'account_deletion.notices.'.$this->type().'.'.$key;
        $values = ['count' => $count, ...$values];

        return [trans_choice($key, $count, $values), trans_choice($key.'_what_to_do', $count, $values)];
    }
}
