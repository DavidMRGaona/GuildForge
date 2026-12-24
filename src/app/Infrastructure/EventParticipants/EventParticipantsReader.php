<?php

declare(strict_types=1);

namespace App\Infrastructure\EventParticipants;

use App\Application\EventParticipants\Contracts\EventParticipantSourceInterface;
use App\Application\EventParticipants\DTOs\EventGuestDTO;
use App\Application\EventParticipants\DTOs\EventParticipantsDTO;
use App\Application\EventParticipants\DTOs\EventParticipantsResultDTO;
use App\Application\EventParticipants\Services\ErasedEventGuestsInterface;
use App\Application\EventParticipants\Services\EventParticipantsInterface;
use App\Application\EventParticipants\Services\EventParticipantSourceRegistryInterface;
use App\Application\Modules\Services\InactiveModulesInterface;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Joins every participant source for an event (core#1004). Sources are built per call, so a
 * source never keeps one request's state; any failure fails the whole read, since a partial list
 * would send a survey to some participants and not others, or treat an event as having nobody.
 *
 * A module that should be running and is not (enabled and compatible, but not loaded) fails it too
 * (core#1202), even when its sources were registered before it broke: half started, what they answer
 * cannot be trusted. Only one that said it offers no source is let through; one whose hook was never
 * read may have had people to name.
 *
 * Whoever cannot be reached is left out of the lists but still counted (core#1173): an account
 * anonymized, deactivated or deleted for good while its source still names it, and the guests a
 * source erased. Bots were never people, so they count nowhere.
 *
 * It also tells the modules which of the guests they erase count already through somebody it still
 * recognises (core#1281), by the very same rule: one address, one person.
 */
final readonly class EventParticipantsReader implements ErasedEventGuestsInterface, EventParticipantsInterface
{
    public const string WARNING_PREFIX = 'event_participants:warned:';

    private const string WARNING_MESSAGE = 'Event participants could not be read';

    private const int ACCOUNT_CHUNK = 500;

    public function __construct(
        private EventParticipantSourceRegistryInterface $registry,
        private Container $container,
        private DailyWarnings $warnings,
        private InactiveModulesInterface $modules,
    ) {}

    public function participantsOf(string $eventId): EventParticipantsResultDTO
    {
        if (! Str::isUuid($eventId)) {
            return EventParticipantsResultDTO::read([], []);
        }

        $people = $this->peopleOf(strtolower($eventId));

        return $people === null
            ? EventParticipantsResultDTO::failed()
            : EventParticipantsResultDTO::read(
                $people['accounts']['ids'],
                $people['guests'],
                $people['erased'] + $this->unreachable($people['accounts'], $people['guests']),
            );
    }

    public function countedAlready(array $guests): array
    {
        $byEvent = [];
        foreach ($guests as $guest) {
            // One that was no address never told anybody apart: each registration counted on its own
            if (Str::isUuid($guest->eventId) && filter_var($guest->email, FILTER_VALIDATE_EMAIL) !== false) {
                $byEvent[strtolower($guest->eventId)][] = $guest;
            }
        }

        // Always in the same order, so two calls at once seldom wait for each other
        ksort($byEvent);

        $counted = [];
        foreach ($byEvent as $eventId => $erased) {
            $emails = $this->emailsStillIn($eventId);

            foreach ($erased as $guest) {
                $email = mb_strtolower($guest->email);
                if (isset($emails[$email])) {
                    $counted[] = $guest->reference;
                }

                $emails[$email] = true;
            }
        }

        return $counted;
    }

    /**
     * The addresses that still tell somebody apart in an event, none when they cannot be read (warned).
     *
     * @return array<string, true>
     */
    private function emailsStillIn(string $eventId): array
    {
        if (! $this->holdEvent($eventId)) {
            return [];
        }

        // Only reads, so it is always undone: a source whose query failed would otherwise leave the
        // whole erasure aborted in PostgreSQL, even one that caught it. The event stays held
        DB::beginTransaction();
        try {
            $people = $this->peopleOf($eventId);
        } finally {
            DB::rollBack();
        }

        if ($people === null) {
            return [];
        }

        $emails = $people['accounts']['emails'] + array_fill_keys($people['accounts']['deactivated'], true);
        foreach ($people['guests'] as $guest) {
            $emails[mb_strtolower($guest->email)] = true;
        }

        return $emails;
    }

    /**
     * Holds the event until the caller commits: two modules erasing the same person at once would
     * otherwise each see the other's registration, and nobody would count them. When it cannot be
     * held (two erasures waiting for each other), the caller's transaction goes on without it.
     */
    private function holdEvent(string $eventId): bool
    {
        DB::beginTransaction();

        try {
            EventModel::query()->withoutGlobalScopes()->whereKey($eventId)->lock('for no key update')->toBase()->value('id');
        } catch (Throwable $exception) {
            DB::rollBack();
            $this->warnings->warn('event_not_held', self::WARNING_MESSAGE, ['reason' => 'event_not_held', 'exception' => $exception::class]);

            return false;
        }

        // Inside the caller's transaction this keeps the row held
        DB::commit();

        return true;
    }

    /**
     * Everybody the sources name, each once, and how many more they only count. Null when any of them
     * cannot be read.
     *
     * @return array{accounts: array{ids: list<string>, emails: array<string, true>, deactivated: array<string, string>, gone: int}, guests: list<EventGuestDTO>, erased: int}|null
     */
    private function peopleOf(string $eventId): ?array
    {
        if ($this->isAnyModuleMissing()) {
            return null;
        }

        /** @var array<string, true> $userIds */
        $userIds = [];
        /** @var array<string, true> $emails */
        $emails = [];
        $guests = [];
        $erased = 0;

        foreach ($this->registry->all() as $class => $module) {
            $participants = $this->ask($class, $module, $eventId);
            if (! $participants instanceof EventParticipantsDTO) {
                return null;
            }

            $erased += $participants->unidentified;

            foreach ($participants->userIds as $userId) {
                $userIds[strtolower($userId)] = true;
            }

            foreach ($participants->guests as $guest) {
                $email = mb_strtolower($guest->email);
                if (isset($emails[$email])) {
                    continue;
                }

                $emails[$email] = true;
                $guests[] = new EventGuestDTO(($module ?? 'core').':'.$guest->reference, $guest->displayName, $guest->email);
            }
        }

        $accounts = $this->accounts(array_keys($userIds));
        if ($accounts === null) {
            return null;
        }

        // Someone who is a guest in one module and has an account in another is reached once, by the account
        $guests = array_values(array_filter(
            $guests,
            static fn (EventGuestDTO $guest): bool => ! isset($accounts['emails'][mb_strtolower($guest->email)]),
        ));

        return ['accounts' => $accounts, 'guests' => $guests, 'erased' => $erased];
    }

    /** Whether a module that may have people to name is not there to be asked, or nobody can tell (warned) */
    private function isAnyModuleMissing(): bool
    {
        $missing = false;

        foreach ($this->registry->unreadableModules() as $module) {
            $this->warnAboutModule($module, 'unreadable_hook');
            $missing = true;
        }

        try {
            $broken = $this->modules->read()->broken;
        } catch (Throwable $exception) {
            $this->warnings->warn('modules_unreadable', self::WARNING_MESSAGE, ['reason' => 'modules_unreadable', 'exception' => $exception::class]);

            return true;
        }

        foreach ($broken as $module) {
            if (! $this->registry->isWithoutSources($module)) {
                $this->warnAboutModule($module, 'module_not_loaded');
                $missing = true;
            }
        }

        return $missing;
    }

    /**
     * How many accounts took part and cannot be reached. A deactivated one whose address is that of
     * a guest is the same person, already counted as the guest.
     *
     * @param  array{ids: list<string>, emails: array<string, true>, deactivated: array<string, string>, gone: int}  $accounts
     * @param  list<EventGuestDTO>  $guests
     */
    private function unreachable(array $accounts, array $guests): int
    {
        $guestEmails = [];
        foreach ($guests as $guest) {
            $guestEmails[mb_strtolower($guest->email)] = true;
        }

        return $accounts['gone'] + count(array_filter(
            $accounts['deactivated'],
            static fn (string $email): bool => ! isset($guestEmails[$email]),
        ));
    }

    private function ask(string $class, ?string $module, string $eventId): ?EventParticipantsDTO
    {
        try {
            $source = $this->container->make($class);
        } catch (Throwable $exception) {
            $this->warn($class, $module, 'unbuildable', $exception);

            return null;
        }

        if (! $source instanceof EventParticipantSourceInterface) {
            $this->warn($class, $module, 'not_a_source');

            return null;
        }

        try {
            return $source->participantsOf($eventId);
        } catch (Throwable $exception) {
            // A source that breaks the contract (an invalid DTO) throws as well
            $this->warn($class, $module, 'threw', $exception);

            return null;
        }
    }

    /**
     * What each account is now. `ids` are the ones that can still be reached, in the order given, with
     * their addresses in lower case (`emails`). The rest took part and only count: `deactivated` ones
     * (soft deleted) by their address, and `gone`, how many are anonymized or no longer exist. Bots
     * are in none. Null when they cannot be read.
     *
     * @param  list<string>  $userIds
     * @return array{ids: list<string>, emails: array<string, true>, deactivated: array<string, string>, gone: int}|null
     */
    private function accounts(array $userIds): ?array
    {
        $accounts = ['ids' => [], 'emails' => [], 'deactivated' => [], 'gone' => 0];
        /** @var array<string, UserModel> $found */
        $found = [];

        try {
            foreach (array_chunk($userIds, self::ACCOUNT_CHUNK) as $chunk) {
                $rows = UserModel::query()->withBots()->withTrashed()->whereIn('id', $chunk)->get(['id', 'email', 'bot_key', 'anonymized_at', 'deleted_at']);
                foreach ($rows as $account) {
                    $found[strtolower((string) $account->id)] = $account;
                }
            }
        } catch (Throwable $exception) {
            $this->warn(UserModel::class, null, 'accounts_unreadable', $exception);

            return null;
        }

        foreach ($userIds as $userId) {
            $account = $found[$userId] ?? null;

            if ($account?->isBot() === true) {
                continue;
            }

            if (! $account instanceof UserModel || $account->anonymized_at !== null) {
                $accounts['gone']++;
            } elseif ($account->trashed()) {
                $accounts['deactivated'][$userId] = mb_strtolower($account->email);
            } else {
                $accounts['ids'][] = $userId;
                $accounts['emails'][mb_strtolower($account->email)] = true;
            }
        }

        return $accounts;
    }

    private function warnAboutModule(string $module, string $reason): void
    {
        $this->warnings->warn($module.'|'.$reason, self::WARNING_MESSAGE, ['module' => $module, 'reason' => $reason]);
    }

    private function warn(string $class, ?string $module, string $reason, ?Throwable $exception = null): void
    {
        $this->warnings->warn(
            $class.'|'.$reason,
            self::WARNING_MESSAGE,
            array_filter([
                'source' => $class,
                'module' => $module ?? 'core',
                'reason' => $reason,
                // Its class only: a message may carry what a person entered
                'exception' => $exception instanceof Throwable ? $exception::class : null,
            ]),
        );
    }
}
