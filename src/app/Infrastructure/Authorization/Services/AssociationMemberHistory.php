<?php

declare(strict_types=1);

namespace App\Infrastructure\Authorization\Services;

use App\Application\Authorization\Contracts\AssociationMemberCountProviderInterface;
use App\Application\Authorization\Contracts\AssociationMemberHistoryProviderInterface;
use App\Application\Authorization\DTOs\AccountMembershipsDTO;
use App\Application\Authorization\DTOs\MemberMovementDTO;
use App\Application\Authorization\DTOs\ProvidedAccountMembershipsDTO;
use App\Application\Authorization\DTOs\ProvidedMemberMovementDTO;
use App\Application\Authorization\Services\AssociationMemberHistoryInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Authorization\Enums\AssociationMemberCountSource;
use App\Domain\Authorization\Enums\AssociationMembershipStatus;
use App\Domain\Authorization\Enums\MemberHistoryGap;
use App\Domain\Authorization\Exceptions\AssociationMemberHistoryUnavailableException;
use App\Domain\Authorization\ValueObjects\AgeBands;
use App\Domain\Authorization\ValueObjects\MembershipDay;
use App\Domain\Authorization\ValueObjects\MembershipPeriod;
use App\Infrastructure\Modules\SingleProviders\ResolvedSingleProvider;
use App\Infrastructure\Modules\SingleProviders\SingleProvider;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Support\DailyWarnings;
use Closure;
use DateTimeImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Reads the association member history (core#1022) from the module that offers it, or from the
 * association member role when no module keeps a members register.
 *
 * Three cases are told apart, so figures of different sources never mix in silence: the history is
 * offered (its answer, or a fault when it cannot be used or breaks the contract), only today's count
 * is (AssociationMemberCountProviderInterface: the history is unknown), or neither (the role).
 *
 * Every fault is warned once a day with the class and the reason only: never a message, an account
 * or a figure.
 */
final readonly class AssociationMemberHistory implements AssociationMemberHistoryInterface
{
    public const string WARNING_PREFIX = 'association_member_history:warned:';

    public const string WARNING_MESSAGE = 'The association member history could not be read';

    /**
     * @param  SingleProvider<AssociationMemberHistoryProviderInterface>  $provider
     * @param  SingleProvider<AssociationMemberCountProviderInterface>  $countProvider  only asked whether it is offered
     * @param  DailyWarnings  $warnings  the same instance the provider warns through
     */
    public function __construct(
        private AssociationRoleHistory $role,
        private SingleProvider $provider,
        private SingleProvider $countProvider,
        private TimezoneServiceInterface $timezone,
        private DailyWarnings $warnings,
    ) {}

    public function membersOn(MembershipDay $day, array $accountIds): AccountMembershipsDTO
    {
        $accountIds = $this->validIds($accountIds);
        $now = $this->now();

        if ($day->isAfter($this->dayOf($now))) {
            return AccountMembershipsDTO::unknown($accountIds, MemberHistoryGap::FutureDay);
        }

        if ($this->provider->isOffered()) {
            return $this->askMembers($day, $accountIds);
        }

        if ($this->countProvider->isOffered()) {
            return AccountMembershipsDTO::unknown($accountIds, MemberHistoryGap::RegisterWithoutHistory);
        }

        return $this->read(fn (): AccountMembershipsDTO => $this->role->membersOn($day, $accountIds, $now));
    }

    public function movement(MembershipPeriod $period, ?AgeBands $bands = null): MemberMovementDTO
    {
        $now = $this->now();
        $today = $this->dayOf($now);

        if ($period->firstDay->isAfter($today)) {
            return MemberMovementDTO::unknown(MemberHistoryGap::FutureDay);
        }

        $period = $period->cutAt($today);

        if ($this->provider->isOffered()) {
            return $this->askMovement($period, $bands);
        }

        if ($this->countProvider->isOffered()) {
            return MemberMovementDTO::unknown(MemberHistoryGap::RegisterWithoutHistory);
        }

        return $this->read(fn (): MemberMovementDTO => $this->role->movement($period, $now));
    }

    /**
     * @param  list<string>  $accountIds
     */
    private function askMembers(MembershipDay $day, array $accountIds): AccountMembershipsDTO
    {
        $provider = $this->resolveProvider();
        [$statuses, $people] = $this->read(fn (): array => $this->peopleAmong($accountIds));

        if ($people === []) {
            return AccountMembershipsDTO::known($statuses, AssociationMemberCountSource::Register, approximate: false);
        }

        $answer = $this->ask(
            $provider,
            static fn (AssociationMemberHistoryProviderInterface $register) => $register->membersOn($day, $people),
            static fn (ProvidedAccountMembershipsDTO $answer): ?string => $answer->brokenRule($people),
        );

        return AccountMembershipsDTO::known(
            [...$statuses, ...$answer->statuses],
            AssociationMemberCountSource::Register,
            $answer->approximate,
        );
    }

    private function askMovement(MembershipPeriod $period, ?AgeBands $bands): MemberMovementDTO
    {
        $provider = $this->resolveProvider();
        $answer = $this->ask(
            $provider,
            static fn (AssociationMemberHistoryProviderInterface $register) => $register->movement($period, $bands),
            static fn (ProvidedMemberMovementDTO $answer): ?string => $answer->brokenRule($bands),
        );

        $source = AssociationMemberCountSource::Register;
        $byAge = $bands instanceof AgeBands ? $answer->closingByAge : null;

        if ($answer->closing === null) {
            return MemberMovementDTO::unknown(MemberHistoryGap::BeforeHistory, $source);
        }

        if ($answer->opening === null || $answer->joined === null || $answer->left === null) {
            return MemberMovementDTO::closingOnly($answer->closing, $period->lastDay, $source, $answer->approximate, MemberHistoryGap::BeforeHistory, $byAge);
        }

        return MemberMovementDTO::known($answer->opening, $answer->joined, $answer->left, $answer->closing, $period->lastDay, $source, $answer->approximate, $byAge);
    }

    /**
     * The register is only asked about people: a bot is never a member, and nothing is told again of
     * an anonymized account or one that does not exist. A deactivated one is asked about, since
     * leaving the site is not leaving the association.
     *
     * @param  list<string>  $accountIds
     * @return array{array<string, AssociationMembershipStatus>, list<string>} what is already settled, and whom to ask about
     */
    private function peopleAmong(array $accountIds): array
    {
        $statuses = array_fill_keys($accountIds, AssociationMembershipStatus::Unknown);
        $people = [];

        if ($accountIds === []) {
            return [$statuses, $people];
        }

        $accounts = UserModel::query()->withBots()->withTrashed()->whereIn('id', $accountIds)->toBase()->get(['id', 'bot_key', 'anonymized_at']);

        foreach ($accounts as $account) {
            $id = strtolower((string) $account->id);

            if ($account->bot_key !== null) {
                $statuses[$id] = AssociationMembershipStatus::NotMember;
            } elseif ($account->anonymized_at === null) {
                $people[] = $id;
            }
        }

        return [$statuses, $people];
    }

    /**
     * @return ResolvedSingleProvider<AssociationMemberHistoryProviderInterface>
     */
    private function resolveProvider(): ResolvedSingleProvider
    {
        // Null here is a fault, already warned: several providers, unbuildable or not a provider
        return $this->provider->resolve() ?? throw AssociationMemberHistoryUnavailableException::providerUnusable();
    }

    /**
     * Asks the register and checks its answer: whatever goes wrong, checking it included, is its fault.
     *
     * @template TAnswer
     *
     * @param  ResolvedSingleProvider<AssociationMemberHistoryProviderInterface>  $provider
     * @param  Closure(AssociationMemberHistoryProviderInterface): TAnswer  $question
     * @param  Closure(TAnswer): (string|null)  $brokenRule
     * @return TAnswer
     */
    private function ask(ResolvedSingleProvider $provider, Closure $question, Closure $brokenRule): mixed
    {
        try {
            $answer = $question($provider->instance);
            $rule = $brokenRule($answer);
        } catch (Throwable $exception) {
            $this->provider->warn($provider, 'threw', $exception);

            throw AssociationMemberHistoryUnavailableException::providerFailed();
        }

        if ($rule !== null) {
            $this->provider->warn($provider, $rule);

            throw AssociationMemberHistoryUnavailableException::providerAnswerInvalid();
        }

        return $answer;
    }

    /**
     * Runs what reads the core's own tables, failing closed.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $read
     * @return TResult
     */
    private function read(Closure $read): mixed
    {
        try {
            return $read();
        } catch (AssociationMemberHistoryUnavailableException $exception) {
            // The only one thrown on purpose while reading: the role cannot say who is a member
            $this->warn('role_requires_two_factor');

            throw $exception;
        } catch (Throwable $exception) {
            $this->warn('history_unreadable', $exception);

            throw AssociationMemberHistoryUnavailableException::historyUnreadable();
        }
    }

    private function warn(string $reason, ?Throwable $exception = null): void
    {
        $this->warnings->warn('core|'.$reason, self::WARNING_MESSAGE, array_filter([
            'reason' => $reason,
            // Its class only: a message may carry what a person entered
            'exception' => $exception instanceof Throwable ? $exception::class : null,
        ]));
    }

    /**
     * @param  list<string>  $accountIds
     * @return list<string> in lower case, each once
     */
    private function validIds(array $accountIds): array
    {
        $ids = [];
        foreach ($accountIds as $accountId) {
            if (Str::isUuid($accountId)) {
                $ids[strtolower($accountId)] = true;
            }
        }

        if (count($ids) > self::MAX_ACCOUNTS) {
            throw new InvalidArgumentException(sprintf('The member history is asked about %d accounts at most at once.', self::MAX_ACCOUNTS));
        }

        return array_keys($ids);
    }

    private function now(): DateTimeImmutable
    {
        return now()->toDateTimeImmutable();
    }

    private function dayOf(DateTimeImmutable $instant): MembershipDay
    {
        return MembershipDay::of($this->timezone->toDisplay($instant));
    }
}
