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

        foreach ($this->registry->all() as $class => $module) {
            $participants = $this->ask($class, $module, $eventId);
            if (! $participants instanceof EventParticipantsDTO) {
                return EventParticipantsResultDTO::failed();
            }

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

        $active = $this->activeAccounts(array_keys($userIds));

        return $active === null
            ? EventParticipantsResultDTO::failed()
            : EventParticipantsResultDTO::read($active, $guests);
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
     * The accounts that can still take part in anything, in the order given: anonymized ones,
     * deactivated ones (soft deleted) and bots (global scope) are left out. Null when they cannot
     * be read.
     *
     * @param  list<string>  $userIds
     * @return list<string>|null
     */
    private function activeAccounts(array $userIds): ?array
    {
        if ($userIds === []) {
            return [];
        }

        try {
            $found = [];
            foreach (array_chunk($userIds, self::ACCOUNT_CHUNK) as $chunk) {
                foreach (UserModel::query()->whereIn('id', $chunk)->whereNull('anonymized_at')->pluck('id') as $id) {
                    $found[strtolower((string) $id)] = true;
                }
            }
        } catch (Throwable $exception) {
            $this->warn(UserModel::class, null, 'accounts_unreadable', $exception);

            return null;
        }

        return array_values(array_filter($userIds, static fn (string $id): bool => isset($found[$id])));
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
