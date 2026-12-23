<?php

declare(strict_types=1);

namespace App\Infrastructure\EventParticipants;

use App\Application\EventParticipants\Contracts\EventParticipantSourceInterface;
use App\Application\EventParticipants\DTOs\EventGuestDTO;
use App\Application\EventParticipants\DTOs\EventParticipantsDTO;
use App\Application\EventParticipants\DTOs\EventParticipantsResultDTO;
use App\Application\EventParticipants\Services\EventParticipantsInterface;
use App\Application\EventParticipants\Services\EventParticipantSourceRegistryInterface;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Str;
use Throwable;

/**
 * Joins every participant source for an event (core#1004). Sources are built per call, so a
 * source never keeps one request's state; any failure fails the whole read, since a partial list
 * would send a survey to some participants and not others, or treat an event as having nobody.
 *
 * Whoever cannot be reached is left out of the lists but still counted (core#1173): an account
 * anonymized, deactivated or deleted for good while its source still names it, and the guests a
 * source erased. Bots were never people, so they count nowhere.
 */
final readonly class EventParticipantsReader implements EventParticipantsInterface
{
    public const string WARNING_PREFIX = 'event_participants:warned:';

    private const int ACCOUNT_CHUNK = 500;

    public function __construct(
        private EventParticipantSourceRegistryInterface $registry,
        private Container $container,
        private DailyWarnings $warnings,
    ) {}

    public function participantsOf(string $eventId): EventParticipantsResultDTO
    {
        if (! Str::isUuid($eventId)) {
            return EventParticipantsResultDTO::read([], []);
        }

        $eventId = strtolower($eventId);
        /** @var array<string, true> $userIds */
        $userIds = [];
        /** @var array<string, true> $emails */
        $emails = [];
        $guests = [];
        $erased = 0;

        foreach ($this->registry->all() as $class => $module) {
            $participants = $this->ask($class, $module, $eventId);
            if (! $participants instanceof EventParticipantsDTO) {
                return EventParticipantsResultDTO::failed();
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
            return EventParticipantsResultDTO::failed();
        }

        // Someone who is a guest in one module and has an account in another is reached once, by the account
        $guests = array_values(array_filter(
            $guests,
            static fn (EventGuestDTO $guest): bool => ! isset($accounts['emails'][mb_strtolower($guest->email)]),
        ));

        return EventParticipantsResultDTO::read($accounts['ids'], $guests, $erased + $this->unreachable($accounts, $guests));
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

    private function warn(string $class, ?string $module, string $reason, ?Throwable $exception = null): void
    {
        $this->warnings->warn(
            $class.'|'.$reason,
            'Event participants could not be read',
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
