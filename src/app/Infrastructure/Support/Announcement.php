<?php

declare(strict_types=1);

namespace App\Infrastructure\Support;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Dispatches an event about something of an account or a role that is already done and saved (core#1191). A
 * listener that fails, usually a module's, costs neither the answer nor whatever comes next: it is logged
 * with the ids and the class of the failure, never its message, which may carry personal data.
 *
 * Not for `UserAnonymized`: whoever erases somebody must hear that a module could not erase its copy.
 */
final class Announcement
{
    public static function aboutUser(object $event, string $userId): void
    {
        self::dispatch($event, ['user_id' => $userId]);
    }

    public static function aboutRole(object $event, string $roleId): void
    {
        self::dispatch($event, ['role_id' => $roleId]);
    }

    /**
     * @param  array<string, string>  $ids
     */
    private static function dispatch(object $event, array $ids): void
    {
        try {
            Event::dispatch($event);
        } catch (Throwable $exception) {
            Log::error('A listener of '.class_basename($event).' failed', [...$ids, 'exception' => $exception::class]);
        }
    }
}
