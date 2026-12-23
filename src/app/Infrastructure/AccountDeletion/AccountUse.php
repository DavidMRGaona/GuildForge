<?php

declare(strict_types=1);

namespace App\Infrastructure\AccountDeletion;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Infrastructure\Persistence\Eloquent\Models\SettingModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Support\DailyWarnings;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * When each account was last used (core#1060), in `users.last_active_at`: every sign-in, and once a day
 * at most afterwards. Never while impersonating, since it is not its owner who uses it. Failing to write
 * it down never costs the request.
 *
 * An account not used since this was deployed has none: it counts from the day the site began to write it
 * down, kept in the settings row COUNTED_SINCE by the first daily run, or from its creation if later.
 */
final readonly class AccountUse
{
    /** ISO 8601 instant in UTC. Never delete it: every account without a last use would start again */
    public const string COUNTED_SINCE = 'account_use_counted_since';

    public const string WARNING_PREFIX = 'account_use:warned:';

    public function __construct(
        private ImpersonationContextInterface $impersonation,
        private TimezoneServiceInterface $timezone,
        private SettingsServiceInterface $settings,
        private DailyWarnings $warnings,
    ) {}

    /** A request of the account: written down unless it already was today */
    public function seen(UserModel $user): void
    {
        $this->quietly(function () use ($user): void {
            $last = $user->last_active_at;

            if ($last === null || $this->timezone->toDisplay($last)->format('Y-m-d') < $this->timezone->today()->format('Y-m-d')) {
                $this->write($user);
            }
        });
    }

    public function signedIn(UserModel $user): void
    {
        $this->quietly(fn () => $this->write($user));
    }

    /**
     * Its owner cancelled the deletion of the account, from a mail that signs nobody in. In the caller's
     * transaction and not quietly: without it, the next run would deactivate the account again.
     */
    public function returned(UserModel $user): void
    {
        $this->write($user);
    }

    /**
     * From when its lack of use counts.
     *
     * @throws RuntimeException when it was never used and the day use began to be written down cannot be read
     */
    public function lastUse(UserModel $user): DateTimeImmutable
    {
        if ($user->last_active_at instanceof Carbon) {
            return $user->last_active_at->toImmutable();
        }

        $since = $this->countedSince();
        $createdAt = $user->created_at?->toImmutable();

        return $createdAt instanceof DateTimeImmutable && $createdAt > $since ? $createdAt : $since;
    }

    /**
     * From now on, unless it already began: a row that is there is never written again, whatever it holds.
     *
     * @return bool whether it begins now
     */
    public function startCounting(): bool
    {
        $now = Carbon::now();

        return SettingModel::query()->insertOrIgnore([
            'id' => (string) Str::uuid7(),
            'key' => self::COUNTED_SINCE,
            'value' => $now->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            'created_at' => $now,
            'updated_at' => $now,
        ]) === 1;
    }

    /**
     * @throws RuntimeException when there is none, or it cannot be trusted
     */
    public function countedSince(): DateTimeImmutable
    {
        $stored = $this->settings->getStored(self::COUNTED_SINCE);
        $since = is_string($stored) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $stored) === 1
            ? CarbonImmutable::createFromFormat('Y-m-d\TH:i:sP', str_replace('Z', '+00:00', $stored))
            : null;

        // Neither a day that does not exist (PHP would read another one) nor one still to come was written by
        // startCounting(): it cannot be trusted
        if (! $since instanceof CarbonImmutable
            || $since->format('Y-m-d\TH:i:s\Z') !== $stored
            || $since > CarbonImmutable::now()) {
            throw new RuntimeException('The day the use of accounts began to be written down cannot be read.');
        }

        return $this->timezone->toStorage($since);
    }

    /**
     * Without the model's events nor `updated_at`: using an account does not change it.
     */
    private function write(UserModel $user): void
    {
        $now = Carbon::now()->startOfSecond();

        UserModel::query()
            ->whereKey($user->getKey())
            ->whereNull('anonymized_at')
            ->toBase()
            ->update(['last_active_at' => $this->timezone->toStorage($now)]);

        // The same copy may be asked again within the request
        $user->setAttribute('last_active_at', $now);
        $user->syncOriginalAttribute('last_active_at');
    }

    /**
     * In a savepoint inside a transaction, so that on PostgreSQL a failure does not spoil it.
     *
     * @param  callable(): void  $write
     */
    private function quietly(callable $write): void
    {
        $level = DB::transactionLevel();

        try {
            if ($this->impersonation->isActive()) {
                return;
            }

            $level === 0 ? $write() : DB::transaction(static fn () => $write());
        } catch (Throwable $exception) {
            // The transaction itself is gone (a lost connection): whoever opened it must not go on without it
            if (DB::transactionLevel() < $level) {
                throw $exception;
            }

            $this->warnings->warn($exception::class, 'The last use of an account could not be written down.', ['exception' => $exception::class]);
        }
    }
}
