<?php

declare(strict_types=1);

namespace App\Infrastructure\PeriodActivities;

use App\Application\Modules\DTOs\ModulesNotRunningDTO;
use App\Application\Modules\Services\InactiveModulesInterface;
use App\Application\PeriodActivities\Contracts\PeriodActivitySourceInterface;
use App\Application\PeriodActivities\DTOs\ActivityPeopleDTO;
use App\Application\PeriodActivities\DTOs\PeriodActivitiesResultDTO;
use App\Application\PeriodActivities\DTOs\PeriodActivityDTO;
use App\Application\PeriodActivities\DTOs\PeriodActivitySourceRegistrationDTO;
use App\Application\PeriodActivities\DTOs\PeriodActivitySourceResultDTO;
use App\Application\PeriodActivities\Services\PeriodActivitiesInterface;
use App\Application\PeriodActivities\Services\PeriodActivitySourceRegistryInterface;
use App\Domain\PeriodActivities\Exceptions\InvalidPeriodActivityException;
use App\Domain\PeriodActivities\PeriodActivityRule;
use App\Domain\PeriodActivities\ValueObjects\ActivityPeriod;
use App\Domain\PeriodActivities\ValueObjects\PeriodActivitySourceType;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Contracts\Container\Container;
use Throwable;

/**
 * Asks every period activity source and checks what it answers (core#1021), failing closed per
 * source. Sources are built per call, so none keeps one request's state. Nothing a module says is
 * trusted: a list with one broken activity is refused whole, since a figure that silently misses
 * something reads as exact; the warning names the activity at fault and the rule it breaks.
 *
 * Accounts are read again for every source: one that was anonymized or deleted took part all the
 * same, so it moves to the unidentified people instead of leaving the figure; a bot (core#863) was
 * never a person, so it leaves it; a deactivated account keeps its id, since whether it was a member
 * then can still be told.
 *
 * A module that should be running and is not (core#1055: enabled and compatible, but not loaded) may
 * have had sources that never registered, so it is unavailable too, never taken for one without them.
 */
final readonly class PeriodActivitiesReader implements PeriodActivitiesInterface
{
    public const string WARNING_PREFIX = 'period_activities:warned:';

    private const string WARNING_MESSAGE = 'Period activities could not be read from a source';

    /** How many account ids one query asks about */
    private const int ACCOUNT_CHUNK = 1000;

    public function __construct(
        private PeriodActivitySourceRegistryInterface $registry,
        private Container $container,
        private DailyWarnings $warnings,
        private InactiveModulesInterface $modules,
    ) {}

    public function activities(ActivityPeriod $period): PeriodActivitiesResultDTO
    {
        /** @var array<string, true> $unavailable */
        $unavailable = [];
        /** @var array<string, non-empty-list<array{PeriodActivitySourceRegistrationDTO, PeriodActivitySourceInterface}>> $byType */
        $byType = [];

        foreach ($this->registry->unreadableModules() as $module) {
            $this->warnAboutModule($module, 'unreadable_hook');
            $unavailable[$module] = true;
        }

        $notRunning = $this->modulesNotRunning();
        foreach ($notRunning->broken ?? [] as $module) {
            $this->warnAboutModule($module, 'module_not_loaded');
            $unavailable[$module] = true;
        }

        foreach ($this->registry->all() as $registration) {
            $built = $this->build($registration);

            if ($built === null) {
                $unavailable[$this->owner($registration)] = true;

                continue;
            }

            [$type, $source] = $built;
            $byType[$type][] = [$registration, $source];
        }

        ksort($byType, SORT_STRING);
        ksort($unavailable, SORT_STRING);
        $results = [];

        foreach ($byType as $type => $sources) {
            $results[] = $this->resultOf($type, $sources, $period);
        }

        $uninstalled = $notRunning->uninstalled ?? [];

        return new PeriodActivitiesResultDTO(
            $results,
            array_keys($unavailable),
            ! $notRunning instanceof ModulesNotRunningDTO,
            array_values(array_diff($notRunning->inactive ?? [], $uninstalled)),
            $uninstalled,
        );
    }

    /** Null (warned) when it cannot be known */
    private function modulesNotRunning(): ?ModulesNotRunningDTO
    {
        try {
            return $this->modules->read();
        } catch (Throwable $exception) {
            $this->warnings->warn('modules_unreadable', self::WARNING_MESSAGE, ['reason' => 'modules_unreadable', 'exception' => $exception::class]);

            return null;
        }
    }

    /**
     * The source and its type, or null (warned) when it cannot be asked: it does not build, is not a
     * source, or its type is invalid or somebody else's.
     *
     * @return array{string, PeriodActivitySourceInterface}|null
     */
    private function build(PeriodActivitySourceRegistrationDTO $registration): ?array
    {
        try {
            $source = $this->container->make($registration->class);

            if (! $source instanceof PeriodActivitySourceInterface) {
                $this->warn($registration, 'not_a_source');

                return null;
            }

            $type = PeriodActivitySourceType::tryFrom($source->type());
        } catch (Throwable $exception) {
            $this->warn($registration, 'unbuildable', $exception);

            return null;
        }

        // A module named `core`, or a type named after somebody else, would pass for their activities
        if ($type?->owner() !== $this->owner($registration) || $registration->module === PeriodActivitySourceType::CORE_OWNER) {
            $this->warn($registration, 'invalid_type');

            return null;
        }

        return [$type->value, $source];
    }

    /**
     * @param  non-empty-list<array{PeriodActivitySourceRegistrationDTO, PeriodActivitySourceInterface}>  $sources
     */
    private function resultOf(string $type, array $sources, ActivityPeriod $period): PeriodActivitySourceResultDTO
    {
        [$registration, $source] = $sources[0];
        $label = $this->label($registration, $source);

        // Which of the two is right is not known, and both together could count a thing twice
        if (count($sources) > 1) {
            foreach ($sources as [$duplicated]) {
                $this->warn($duplicated, 'duplicate_type');
            }

            return PeriodActivitySourceResultDTO::failed($type, $label ?? $type);
        }

        $activities = $label === null ? null : $this->ask($registration, $source, $period);

        return $label === null || $activities === null
            ? PeriodActivitySourceResultDTO::failed($type, $label ?? $type)
            : PeriodActivitySourceResultDTO::read($type, $label, $activities);
    }

    /** Null (warned) when it throws or is blank */
    private function label(PeriodActivitySourceRegistrationDTO $registration, PeriodActivitySourceInterface $source): ?string
    {
        try {
            $label = trim($source->label());
        } catch (Throwable $exception) {
            $this->warn($registration, 'no_label', $exception);

            return null;
        }

        if ($label === '') {
            $this->warn($registration, 'no_label');

            return null;
        }

        return $label;
    }

    /**
     * What the source answers for the period, checked and with its people read again, or null
     * (warned) when anything in it is wrong.
     *
     * @return list<PeriodActivityDTO>|null
     */
    private function ask(PeriodActivitySourceRegistrationDTO $registration, PeriodActivitySourceInterface $source, ActivityPeriod $period): ?array
    {
        try {
            $activities = $source->activities($period);
        } catch (InvalidPeriodActivityException $exception) {
            $this->warn($registration, $exception->rule instanceof PeriodActivityRule ? 'broke_contract' : 'threw', $exception, $exception->activityId);

            return null;
        } catch (Throwable $exception) {
            $this->warn($registration, 'threw', $exception);

            return null;
        }

        $problem = $this->problemOf($activities, $period);
        if ($problem !== null) {
            [$reason, $activityId] = $problem;
            $this->warn($registration, $reason, activityId: $activityId);

            return null;
        }

        try {
            return $this->withPeopleReadAgain($activities);
        } catch (Throwable $exception) {
            $this->warn($registration, 'accounts_unreadable', $exception);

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

    private function owner(PeriodActivitySourceRegistrationDTO $registration): string
    {
        return $registration->module ?? PeriodActivitySourceType::CORE_OWNER;
    }

    private function warnAboutModule(string $module, string $reason): void
    {
        $this->warnings->warn($module.'|'.$reason, self::WARNING_MESSAGE, ['module' => $module, 'reason' => $reason]);
    }

    /**
     * Told once a day per source, reason, rule and activity, so once a broken row is mended the next
     * one is told too. An exception goes by its class only: a message may carry what a person entered.
     */
    private function warn(PeriodActivitySourceRegistrationDTO $registration, string $reason, ?Throwable $exception = null, ?string $activityId = null): void
    {
        $located = $exception instanceof InvalidPeriodActivityException ? $exception : null;
        $rule = $located?->rule?->value;

        $this->warnings->warn(
            implode('|', [$registration->class, $reason, $rule, $activityId]),
            self::WARNING_MESSAGE,
            array_filter([
                'source' => $registration->class,
                'module' => $this->owner($registration),
                'reason' => $reason,
                'activity' => $activityId,
                'rule' => $rule,
                'exception' => $located->causedBy ?? ($exception instanceof Throwable ? $exception::class : null),
            ], static fn (?string $value): bool => $value !== null),
        );
    }
}
