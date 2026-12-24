<?php

declare(strict_types=1);

namespace App\Notifications\AccountDeletion;

use App\Application\AccountDeletion\DTOs\ModulesLeftOutDTO;
use App\Filament\Resources\UserResource;

/**
 * What one daily run over many accounts did (core#1060, core#1265): one notice for all of them, with a line
 * for each thing there is to say and, in the mail, how to put it right next to it.
 */
abstract class AccountsRunNotification extends AccountDeletionsNotification
{
    /** The lines about modules an erasure still to come would not cover */
    protected const string MODULES_TO_BE_LEFT_OUT = 'modules_to_be_left_out';

    /** The same once it is done */
    protected const string MODULES_LEFT_OUT = 'modules_left_out';

    /**
     * What happened and what to do about it, a pair for each thing.
     *
     * @return list<array{string, string}>
     */
    abstract protected function factsWithWhatToDo(): array;

    /** Whether what it tells of is put right on the modules page rather than on the users one */
    abstract protected function isAboutModules(): bool;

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

    protected function action(): string
    {
        return $this->isAboutModules() ? parent::action() : 'account_deletion.notices.users_action';
    }

    protected function path(): string
    {
        return $this->isAboutModules() ? parent::path() : UserResource::getUrl(isAbsolute: false);
    }

    /**
     * @param  self::MODULES_TO_BE_LEFT_OUT|self::MODULES_LEFT_OUT  $lines
     * @param  ModulesLeftOutDTO  $modules  as the panel names them
     * @return list<array{string, string}>
     */
    protected function aboutModules(string $lines, ModulesLeftOutDTO $modules): array
    {
        $pairs = [];

        foreach (['inactive' => $modules->inactive, 'uninstalled' => $modules->uninstalled, 'undeclared' => $modules->undeclared] as $kind => $names) {
            if ($names !== []) {
                $key = 'account_deletion.notices.'.$lines.'.'.$kind;
                $pairs[] = [(string) __($key, [$kind => implode(', ', $names)]), (string) __($key.'_what_to_do')];
            }
        }

        return $pairs;
    }

    /**
     * @param  array<string, string>  $values
     * @return array{string, string}
     */
    protected function pair(string $key, int $count, array $values = []): array
    {
        $key = 'account_deletion.notices.'.$this->type().'.'.$key;
        $values = ['count' => $count, ...$values];

        return [trans_choice($key, $count, $values), trans_choice($key.'_what_to_do', $count, $values)];
    }
}
