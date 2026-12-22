<?php

declare(strict_types=1);

namespace App\Notifications\AccountDeletion;

use App\Application\Services\TimezoneServiceInterface;
use DateTimeImmutable;

/**
 * Accounts wait to be anonymized while installed modules are not running (core#1057): their data in
 * those modules would stay. In time to turn them on.
 */
final class InactiveModulesNotification extends AccountDeletionsNotification
{
    /**
     * @param  list<string>  $modules  as the panel names them
     * @param  string  $firstDue  ISO 8601 instant the first account is due
     */
    public function __construct(
        public readonly int $accounts,
        public readonly array $modules,
        public readonly string $firstDue,
    ) {}

    protected function type(): string
    {
        return 'inactive_modules';
    }

    protected function accounts(): int
    {
        return $this->accounts;
    }

    protected function values(): array
    {
        return [
            'modules' => implode(', ', $this->modules),
            'date' => app(TimezoneServiceInterface::class)->format(new DateTimeImmutable($this->firstDue), 'd/m/Y'),
        ];
    }
}
