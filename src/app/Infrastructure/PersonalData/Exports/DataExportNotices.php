<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Exports;

use App\Application\Services\SiteBrandingServiceInterface;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Notifications\PersonalData\DataExportFailedNotification;
use App\Notifications\PersonalData\DataExportReadyNotification;
use App\Notifications\PersonalData\DataExportRequestedNotification;
use Closure;
use DateTimeInterface;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The mails about a copy of somebody's data (core#1058), always sent (category core.account-security):
 * one the person did not ask for is how they learn somebody else is inside their account. None carries
 * the file. A mail that cannot be queued is logged and never costs the request or the copy.
 */
final readonly class DataExportNotices
{
    public function __construct(
        private SiteBrandingServiceInterface $branding,
    ) {}

    public function requested(string $userId): void
    {
        $this->send($userId, static fn (string $site): Notification => new DataExportRequestedNotification($site, now()->toIso8601String()));
    }

    /**
     * @param  list<string>  $inactiveModules  names of the modules left out
     * @param  list<string>  $undeclaredModules  names of the ones that did not say what they keep
     */
    public function ready(string $userId, string $exportId, DateTimeInterface $expiresAt, array $inactiveModules, array $undeclaredModules): void
    {
        $this->send($userId, static fn (string $site): Notification => new DataExportReadyNotification($site, $exportId, $expiresAt->format(DATE_ATOM), $inactiveModules, $undeclaredModules));
    }

    public function failed(string $userId): void
    {
        $this->send($userId, static fn (string $site): Notification => new DataExportFailedNotification($site));
    }

    /**
     * @param  Closure(string): Notification  $notification
     */
    private function send(string $userId, Closure $notification): void
    {
        try {
            $user = UserModel::query()->find($userId);

            if (! $user instanceof UserModel || $user->anonymized_at !== null) {
                return;
            }

            $user->notify($notification($this->branding->siteName()));
        } catch (Throwable $exception) {
            Log::error('A mail about a data export could not be sent.', ['user_id' => $userId, 'exception' => $exception::class]);
        }
    }
}
