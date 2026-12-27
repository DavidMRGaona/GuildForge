<?php

declare(strict_types=1);

namespace App\Infrastructure\PeriodActivities;

use App\Application\Modules\Services\InactiveModulesInterface;
use App\Application\PeriodActivities\Contracts\PeriodActivitySourceInterface;
use App\Application\PeriodActivities\DTOs\ActivityPeopleDTO;
use App\Application\PeriodActivities\DTOs\PeriodActivitiesResultDTO;
use App\Application\PeriodActivities\DTOs\PeriodActivityDTO;
use App\Application\PeriodActivities\DTOs\PeriodActivitySourceResultDTO;
use App\Application\PeriodActivities\Services\PeriodActivitiesInterface;
use App\Application\PeriodActivities\Services\PeriodActivitySourceRegistryInterface;
use App\Application\PeriodSources\DTOs\PeriodSourceRegistrationDTO;
use App\Domain\PeriodActivities\Exceptions\InvalidPeriodActivityException;
use App\Domain\PeriodActivities\PeriodActivityRule;
use App\Domain\PeriodActivities\ValueObjects\ActivityPeriod;
use App\Infrastructure\PeriodSources\PeriodSourcesReader;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Contracts\Container\Container;
use Throwable;

/**
 * Asks every period activity source and checks what it answers (core#1021), failing closed per
 * source. Nothing a module says is trusted: a list with one broken activity is refused whole, since
 * a figure that silently misses something reads as exact; the warning names the activity at fault
 * and the rule it breaks. Which sources can be asked is decided by PeriodSourcesReader.
 *
 * Accounts are read again for every source: one that was anonymized or deleted took part all the
 * same, so it moves to the unidentified people instead of leaving the figure; a bot (core#863) was
 * never a person, so it leaves it; a deactivated account keeps its id, since whether it was a member
 * then can still be told.
 *
 * @extends PeriodSourcesReader<PeriodActivitySourceInterface>
 */
final readonly class PeriodActivitiesReader extends PeriodSourcesReader implements PeriodActivitiesInterface
{
    public const string WARNING_PREFIX = 'period_activities:warned:';

    /** How many account ids one query asks about */
    private const int ACCOUNT_CHUNK = 1000;

    public function __construct(
        PeriodActivitySourceRegistryInterface $registry,
        Container $container,
        DailyWarnings $warnings,
        InactiveModulesInterface $modules,
    ) {
        parent::__construct($registry, $container, $warnings, $modules);
    }

    public function activities(ActivityPeriod $period): PeriodActivitiesResultDTO
    {
        $reading = $this->readSources(
            fn (PeriodSourceRegistrationDTO $registration, PeriodActivitySourceInterface $source, string $type): ?array => $this->ask($registration, $source, $type, $period),
        );

        return new PeriodActivitiesResultDTO(
            array_map(static fn (array $source): PeriodActivitySourceResultDTO => $source['answer'] === null
                ? PeriodActivitySourceResultDTO::failed($source['type'], $source['label'])
                : PeriodActivitySourceResultDTO::read($source['type'], $source['label'], $source['answer']), $reading->sources),
            $reading->unavailableModules,
            $reading->modulesUnreadable,
            $reading->inactiveModules,
            $reading->uninstalledModules,
        );
    }

    protected function contract(): string
    {
        return PeriodActivitySourceInterface::class;
    }

    protected function warningMessage(): string
    {
        return 'Period activities could not be read from a source';
    }

    /**
     * What the source answers for the period, checked and with its people read again, or null
     * (warned) when anything in it is wrong.
     *
     * @return list<PeriodActivityDTO>|null
     */
    private function ask(PeriodSourceRegistrationDTO $registration, PeriodActivitySourceInterface $source, string $type, ActivityPeriod $period): ?array
    {
        try {
            $activities = $source->activities($period);
        } catch (InvalidPeriodActivityException $exception) {
            $this->warnAbout($registration, $type, $exception->rule instanceof PeriodActivityRule ? 'broke_contract' : 'threw', $exception, $exception->activityId);

            return null;
        } catch (Throwable $exception) {
            $this->warnAbout($registration, $type, 'threw', $exception);

            return null;
        }

        $problem = $this->problemOf($activities, $period);
        if ($problem !== null) {
            [$reason, $activityId] = $problem;
            $this->warnAbout($registration, $type, $reason, activityId: $activityId);

            return null;
        }

        try {
            return $this->withPeopleReadAgain($activities);
        } catch (Throwable $exception) {
            $this->warnAbout($registration, $type, 'accounts_unreadable', $exception);

            return null;
        }
    }

    /**
     * Why the answer is refused and the activity at fault, or null when it is right. Read as mixed:
     * a module may answer anything, whatever its PHPDoc says.
     *
     * @return array{string, ?string}|null
     */
    private function problemOf(mixed $activities, ActivityPeriod $period): ?array
    {
        if (! is_array($activities) || ! array_is_list($activities)) {
            return ['broke_contract', null];
        }

        $seen = [];
        foreach ($activities as $activity) {
            if (! $activity instanceof PeriodActivityDTO) {
                return ['broke_contract', null];
            }

            if (isset($seen[$activity->id])) {
                return ['repeated_id', $activity->id];
            }

            if (! $period->contains($activity->startsAt)) {
                return ['outside_period', $activity->id];
            }

            $seen[$activity->id] = true;
        }

        return null;
    }

    /**
     * @param  list<PeriodActivityDTO>  $activities
     * @return list<PeriodActivityDTO>
     */
    private function withPeopleReadAgain(array $activities): array
    {
        /** @var array<string, true> $userIds */
        $userIds = [];
        foreach ($activities as $activity) {
            foreach ([$activity->attendance->people, $activity->volunteers] as $people) {
                $userIds += array_fill_keys($people->userIds ?? [], true);
            }
        }

        if ($userIds === []) {
            return $activities;
        }

        $accounts = $this->accounts(array_map(strval(...), array_keys($userIds)));

        return array_map(static fn (PeriodActivityDTO $activity): PeriodActivityDTO => $activity->withPeople(
            $activity->attendance->isKnown()
                ? $activity->attendance->withPeople(self::readAgain($activity->attendance->people, $accounts))
                : $activity->attendance,
            $activity->volunteers instanceof ActivityPeopleDTO ? self::readAgain($activity->volunteers, $accounts) : null,
        ), $activities);
    }

    /**
     * @param  array{known: array<string, true>, bots: array<string, true>}  $accounts
     */
    private static function readAgain(ActivityPeopleDTO $people, array $accounts): ActivityPeopleDTO
    {
        $userIds = [];
        $unidentified = $people->unidentified;

        foreach ($people->userIds as $userId) {
            if (isset($accounts['known'][$userId])) {
                $userIds[] = $userId;
            } elseif (! isset($accounts['bots'][$userId])) {
                // Anonymized, or deleted for good while its source still counts it: somebody took part, and nobody can tell who any more
                $unidentified++;
            }
        }

        return new ActivityPeopleDTO($userIds, $people->guests, $unidentified);
    }

    /**
     * Which of the ids are people that can still be told apart (deactivated ones too) and which are bots.
     *
     * @param  list<string>  $userIds
     * @return array{known: array<string, true>, bots: array<string, true>}
     */
    private function accounts(array $userIds): array
    {
        $accounts = ['known' => [], 'bots' => []];

        foreach (array_chunk($userIds, self::ACCOUNT_CHUNK) as $chunk) {
            $found = UserModel::query()->withBots()->withTrashed()->whereIn('id', $chunk)->whereNull('anonymized_at')->get(['id', 'bot_key']);

            foreach ($found as $account) {
                $accounts[$account->isBot() ? 'bots' : 'known'][strtolower((string) $account->id)] = true;
            }
        }

        return $accounts;
    }

    /** Told once a day per rule and activity too, so once a broken row is mended the next one is told */
    private function warnAbout(PeriodSourceRegistrationDTO $registration, string $type, string $reason, ?Throwable $exception = null, ?string $activityId = null): void
    {
        $located = $exception instanceof InvalidPeriodActivityException ? $exception : null;

        $this->warn(
            $registration,
            $reason,
            $type,
            $located->causedBy ?? ($exception instanceof Throwable ? $exception::class : null),
            ['rule' => $located?->rule?->value, 'activity' => $activityId],
        );
    }
}
