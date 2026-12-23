<?php

declare(strict_types=1);

namespace App\Notifications\PersonalData;

use App\Application\Services\TimezoneServiceInterface;
use App\Infrastructure\PersonalData\Exports\DataExportLinks;
use App\Infrastructure\PersonalData\ModuleLabels;
use DateTimeImmutable;

/**
 * The copy can be downloaded. The address is signed and only works for the account that asked, signed
 * in: whoever reads the mail elsewhere gets nothing from it.
 */
final class DataExportReadyNotification extends DataExportNotification
{
    /**
     * @param  string  $expiresAt  ISO 8601 instant
     * @param  list<string>  $inactiveModules  names of the modules the copy leaves out
     * @param  list<string>  $undeclaredModules  names of the ones that did not say what they keep
     */
    public function __construct(
        string $siteName,
        private readonly string $exportId,
        private readonly string $expiresAt,
        private readonly array $inactiveModules,
        private readonly array $undeclaredModules,
    ) {
        parent::__construct($siteName);
    }

    protected function type(): string
    {
        return 'ready';
    }

    protected function extraLines(): array
    {
        $lines = [$this->text('until', ['until' => app(TimezoneServiceInterface::class)->format($this->expiry())])];

        foreach (['missing' => $this->inactiveModules, 'undeclared' => $this->undeclaredModules] as $line => $modules) {
            if ($modules !== []) {
                $lines[] = $this->text($line, ['modules' => implode(', ', app(ModuleLabels::class)->of($modules))]);
            }
        }

        return $lines;
    }

    protected function notYouKey(): string
    {
        return 'not_asked';
    }

    protected function actionKey(): string
    {
        return 'ready.action';
    }

    protected function actionUrl(): string
    {
        return DataExportLinks::download($this->exportId, $this->expiry());
    }

    private function expiry(): DateTimeImmutable
    {
        return new DateTimeImmutable($this->expiresAt);
    }
}
