<?php

declare(strict_types=1);

namespace App\Infrastructure\Authorization\Services;

use App\Application\Authorization\Contracts\AssociationMemberCountProviderInterface;
use App\Application\Authorization\Contracts\AssociationMemberHistoryProviderInterface;
use App\Application\Authorization\Services\MembersRegisterMemoryInterface;
use App\Application\Modules\Services\SingleProviderRegistryInterface;
use App\Infrastructure\Persistence\Eloquent\Models\AccountInactivityNoticeModel;
use App\Infrastructure\Persistence\Eloquent\Models\SettingModel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * In the settings row SEEN_AT, read from the table and never from the cache. That it is there says it,
 * whatever it holds: only the administration takes it away.
 */
final readonly class MembersRegisterMemory implements MembersRegisterMemoryInterface
{
    /** ISO 8601 instant in UTC, only to know since when */
    public const string SEEN_AT = 'members_register_seen_at';

    public function __construct(
        private SingleProviderRegistryInterface $providers,
    ) {}

    public function remember(): void
    {
        if (! $this->isOffered()) {
            return;
        }

        $now = Carbon::now();

        SettingModel::query()->insertOrIgnore([
            'id' => (string) Str::uuid7(),
            'key' => self::SEEN_AT,
            'value' => $now->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function isMissing(): bool
    {
        return ! $this->isOffered() && SettingModel::query()->where('key', self::SEEN_AT)->exists();
    }

    public function retire(string $actorId): bool
    {
        if ($this->isOffered()) {
            return false;
        }

        DB::transaction(static function () use ($actorId): void {
            if (SettingModel::query()->where('key', self::SEEN_AT)->delete() === 0) {
                return; // Somebody else has just said it
            }

            // Given while the register could still tell who had joined since: everybody is warned from the start.
            // Together with the row, so that no run finds one without the other
            AccountInactivityNoticeModel::query()->delete();
            // Not when it is undone, as while impersonating
            DB::afterCommit(static fn () => Log::info('The site keeps no members register any more, said from the panel', ['actor_id' => $actorId]));
        });

        return true;
    }

    /** Working or not: one that fails when asked is still there, and its reader fails closed */
    private function isOffered(): bool
    {
        return $this->providers->registrationsOf(AssociationMemberHistoryProviderInterface::class) !== []
            || $this->providers->registrationsOf(AssociationMemberCountProviderInterface::class) !== [];
    }
}
