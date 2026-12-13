<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Services;

use App\Application\Messaging\Services\MessagingPreferencesInterface;
use App\Domain\Messaging\Enums\WhoCanWrite;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Throwable;

final readonly class MessagingPreferences implements MessagingPreferencesInterface
{
    public function __construct(private LoggerInterface $logger) {}

    public function whoCanWrite(string $userId): WhoCanWrite
    {
        $userId = strtolower($userId);

        return $this->whoCanWriteAmong([$userId])[$userId];
    }

    public function whoCanWriteAmong(array $userIds): array
    {
        $userIds = array_values(array_unique(array_map(strtolower(...), $userIds)));
        if ($userIds === []) {
            return [];
        }

        try {
            $stored = DB::table('messaging_preferences')->whereIn('user_id', $userIds)->pluck('who_can_write', 'user_id')->all();
        } catch (Throwable $e) {
            $this->logger->warning('Messaging preferences unreadable; nobody is written to meanwhile', ['exception' => $e::class]);

            return array_fill_keys($userIds, WhoCanWrite::Nobody);
        }

        $preferences = [];
        foreach ($userIds as $userId) {
            $preferences[$userId] = WhoCanWrite::fromStored($stored[$userId] ?? null);
        }

        return $preferences;
    }

    public function whoCanWriteOrFail(string $userId): WhoCanWrite
    {
        return WhoCanWrite::fromStored(DB::table('messaging_preferences')->where('user_id', strtolower($userId))->value('who_can_write'));
    }

    public function save(string $userId, WhoCanWrite $whoCanWrite): void
    {
        $now = Carbon::now();
        DB::table('messaging_preferences')->upsert(
            [['user_id' => strtolower($userId), 'who_can_write' => $whoCanWrite->value, 'created_at' => $now, 'updated_at' => $now]],
            ['user_id'],
            ['who_can_write', 'updated_at'],
        );
    }
}
