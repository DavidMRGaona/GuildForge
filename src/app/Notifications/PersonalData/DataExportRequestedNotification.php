<?php

declare(strict_types=1);

namespace App\Notifications\PersonalData;

use App\Application\Services\TimezoneServiceInterface;
use DateTimeImmutable;

/**
 * «Se ha pedido una copia de tus datos»: sent as soon as it is asked for, before there is anything to
 * download, so whoever did not ask has time to react.
 */
final class DataExportRequestedNotification extends DataExportNotification
{
    /**
     * @param  string  $requestedAt  ISO 8601 instant, shown in the display zone
     */
    public function __construct(
        string $siteName,
        private readonly string $requestedAt,
    ) {
        parent::__construct($siteName);
    }

    protected function type(): string
    {
        return 'requested';
    }

    protected function values(): array
    {
        return ['when' => app(TimezoneServiceInterface::class)->format(new DateTimeImmutable($this->requestedAt))];
    }
}
