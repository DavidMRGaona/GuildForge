<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData;

use App\Domain\PersonalData\ValueObjects\PersonReference;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The people a notice or a digest line declares it names (core#1152): which references are worth
 * keeping, whether any of them is already erased, and their rows.
 */
final class NamedPeople
{
    public const string WARNING_PREFIX = 'notices:warned:';

    private const int CHUNK = 500;

    /**
     * Only the valid references. A guest's absent account is left out in silence. An invalid one is
     * left out with a warning, once a day per notification and reason, that never says what it held:
     * a mistake there costs neither the notice nor the mail.
     *
     * @param  array<array-key, mixed>  $people  As a module gave them.
     * @return list<PersonReference>
     */
    public static function valid(array $people, string $notification): array
    {
        $valid = [];

        foreach ($people as $person) {
            if ($person instanceof PersonReference && $person->isValid()) {
                $valid[] = $person;

                continue;
            }

            if ($person instanceof PersonReference && $person->isAbsent()) {
                continue;
            }

            $reason = $person instanceof PersonReference ? $person->problem : 'not_a_reference';
            (new DailyWarnings(self::WARNING_PREFIX, static fn () => Cache::store()))->warn(
                $notification.'|'.$reason,
                'A notice names somebody with an invalid reference; it is kept, but erasing that person will not find it.',
                ['notification' => $notification, 'reason' => $reason],
            );
        }

        return $valid;
    }

    /**
     * Whether any of the accounts is anonymized, so a text naming it is no longer to be kept. Inside
     * the transaction that keeps it: the share lock waits for an erasure under way
     * (AccountRowLock) and then reads what it left, and an erasure that comes later waits for the
     * text to be kept, and finds it. Taken before any row of a notice, as the erasure does, and in
     * order of id, so they never wait for each other. SQLite has no row locks.
     *
     * An account that does not exist is not erased, only unknown.
     *
     * @param  list<PersonReference>  $people
     */
    public static function anyErased(array $people): bool
    {
        $accounts = array_values(array_unique(array_filter(array_map(static fn (PersonReference $person): ?string => $person->accountId(), $people))));

        return $accounts !== [] && UserModel::query()
            ->withBots()
            ->withTrashed()
            ->whereKey($accounts)
            ->orderBy('id')
            ->sharedLock()
            ->get(['id', 'anonymized_at'])
            ->contains(static fn (UserModel $account): bool => $account->anonymized_at !== null);
    }

    /**
     * @param  string  $table  Its two columns are $owner and `reference`, both the key.
     * @param  list<PersonReference>  $people
     */
    public static function keep(string $table, string $owner, string $id, array $people): void
    {
        foreach (self::chunks($people) as $references) {
            DB::table($table)->insertOrIgnore(array_map(static fn (string $reference): array => [$owner => $id, 'reference' => $reference], $references));
        }
    }

    /**
     * What is stored for them, each once, in parts that fit a query.
     *
     * @param  list<PersonReference>  $people
     * @return list<list<string>>
     */
    public static function chunks(array $people): array
    {
        return array_chunk(self::values($people), self::CHUNK);
    }

    /**
     * @param  list<PersonReference>  $people
     * @return list<string>
     */
    private static function values(array $people): array
    {
        return array_values(array_unique(array_filter(array_map(static fn (PersonReference $person): ?string => $person->value(), $people))));
    }
}
