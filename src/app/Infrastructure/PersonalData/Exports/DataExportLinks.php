<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Exports;

use DateTimeInterface;
use Illuminate\Support\Facades\URL;

/**
 * The address a copy is downloaded from (core#1058): signed until the copy expires, and useless without
 * the session of the account that asked for it.
 */
final class DataExportLinks
{
    public const string ROUTE = 'profile.data-export.download';

    public static function download(string $exportId, DateTimeInterface $expiresAt): string
    {
        return URL::temporarySignedRoute(self::ROUTE, $expiresAt, ['export' => $exportId]);
    }
}
