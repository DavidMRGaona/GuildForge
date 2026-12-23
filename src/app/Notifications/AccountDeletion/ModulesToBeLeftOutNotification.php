<?php

declare(strict_types=1);

namespace App\Notifications\AccountDeletion;

use App\Application\Services\TimezoneServiceInterface;
use DateTimeImmutable;

/**
 * Accounts wait to be anonymized while some modules would not follow (core#1057): in time to turn them
 * on, update them or install them again.
 */
final class ModulesToBeLeftOutNotification extends UncoveredModulesNotification
{
    /**
     * @param  list<string>  $inactiveModules  as the panel names them
     * @param  list<string>  $undeclaredModules  as the panel names them
     * @param  list<string>  $uninstalledModules  as the panel named them
     * @param  string  $firstDue  ISO 8601 instant the first account is due
     */
    public function __construct(
        int $accounts,
        array $inactiveModules,
        array $undeclaredModules,
        array $uninstalledModules,
        public readonly string $firstDue,
    ) {
        parent::__construct($accounts, $inactiveModules, $undeclaredModules, $uninstalledModules);
    }

    protected function type(): string
    {
        return 'modules_to_be_left_out';
    }

    protected function values(): array
    {
        return [
            ...parent::values(),
            'date' => app(TimezoneServiceInterface::class)->format(new DateTimeImmutable($this->firstDue), 'd/m/Y'),
        ];
    }

    protected function whatToDo(): array
    {
        return [...parent::whatToDo(), $this->text('once')];
    }
}
