<?php

declare(strict_types=1);

namespace App\Infrastructure\Authorization\Services;

use App\Application\Authorization\Contracts\AssociationMemberCountProviderInterface;
use App\Application\Authorization\DTOs\AssociationMemberCountDTO;
use App\Application\Authorization\Services\AssociationMemberCountInterface;
use App\Application\Authorization\Services\AssociationMembershipServiceInterface;
use App\Application\Modules\Services\SingleProviderRegistryInterface;
use App\Domain\Authorization\Enums\AssociationMemberCountSource;
use App\Domain\Authorization\Exceptions\AssociationMemberCountUnavailableException;
use App\Infrastructure\Modules\SingleProviders\ResolvedSingleProvider;
use App\Infrastructure\Modules\SingleProviders\SingleProvider;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/**
 * Counts the association members now (core#1017). With a provider (one module at most, through
 * the single provider registry of core#1018), its figure. Unlike other single-provider contracts,
 * «nobody offers it» and «it cannot be used» are told apart: without a provider the role is
 * counted, while a provider that cannot be built, is not one, throws, breaks the contract or has
 * a rival never falls back to the role, since the two figures differ (the register counts members
 * without an account).
 *
 * Without a provider, the configured role's holders in one query: the related accounts' global
 * scopes leave out deactivated accounts and bots, and anonymized ones are left out here.
 *
 * Why that is the active-role rule (ActiveRoleResolver): the association role is the one that
 * decides membership, so a membership requirement on it is always met by its own holders, and
 * no other role of an account can pause it. Only a two-factor requirement could, and the role
 * editor refuses it on this role (RoleRestrictionRule::canRequireTwoFactor()); written by other
 * means, the count fails closed rather than count holders the membership service would not take
 * for members.
 *
 * Every failure is warned once a day with the class and the reason only, never a message.
 */
final readonly class AssociationMemberCount implements AssociationMemberCountInterface
{
    public const string WARNING_PREFIX = 'association_member_count:warned:';

    public const string WARNING_MESSAGE = 'The association members could not be counted';

    /**
     * @param  SingleProvider<AssociationMemberCountProviderInterface>  $provider
     * @param  DailyWarnings  $warnings  the same instance the provider warns through
     */
    public function __construct(
        private AssociationMembershipServiceInterface $membership,
        private SingleProviderRegistryInterface $registry,
        private SingleProvider $provider,
        private DailyWarnings $warnings,
    ) {}

    public function current(): AssociationMemberCountDTO
    {
        // In memory: nobody offering it is a site without the module, not a fault
        $registrations = $this->registry->registrationsOf(AssociationMemberCountProviderInterface::class);

        if ($registrations === []) {
            return $this->countHolders();
        }

        return AssociationMemberCountDTO::counted($this->askProvider(count($registrations)), AssociationMemberCountSource::Register);
    }

    /**
     * @return int<0, max>
     */
    private function askProvider(int $registrations): int
    {
        // Null here is a fault, already warned: several providers, unbuildable or not a provider
        $resolved = $this->provider->resolve();

        if (! $resolved instanceof ResolvedSingleProvider) {
            throw $registrations > 1
                ? AssociationMemberCountUnavailableException::severalProviders()
                : AssociationMemberCountUnavailableException::providerFailed();
        }

        try {
            $count = $resolved->instance->currentCount();
        } catch (Throwable $exception) {
            $this->provider->warn($resolved, 'threw', $exception);

            throw AssociationMemberCountUnavailableException::providerFailed();
        }

        // @phpstan-ignore smaller.alwaysFalse (what a provider breaking the contract could answer)
        if ($count < 0) {
            $this->provider->warn($resolved, 'broke_contract');

            throw AssociationMemberCountUnavailableException::providerAnswerInvalid();
        }

        return $count;
    }

    private function countHolders(): AssociationMemberCountDTO
    {
        try {
            $roleName = $this->membership->roleName();

            $role = $roleName === null ? null : RoleModel::query()
                ->select(['roles.id', 'roles.requires_two_factor'])
                ->where('roles.name', $roleName)
                ->withCount(['users as holders_count' => static fn (Builder $accounts): Builder => $accounts->whereNull('users.anonymized_at')])
                ->first();
        } catch (Throwable $exception) {
            $this->warnAboutRole('members_unreadable', $exception);

            throw AssociationMemberCountUnavailableException::membersUnreadable();
        }

        // A forbidden setting or a role that does not exist: nobody is a member, and that is not a 0
        if (! $role instanceof RoleModel) {
            return AssociationMemberCountDTO::notConfigured();
        }

        if ($role->requires_two_factor) {
            $this->warnAboutRole('role_requires_two_factor');

            throw AssociationMemberCountUnavailableException::roleRequiresTwoFactor();
        }

        return AssociationMemberCountDTO::counted(
            max(0, (int) $role->getAttribute('holders_count')),
            AssociationMemberCountSource::Role,
        );
    }

    private function warnAboutRole(string $reason, ?Throwable $exception = null): void
    {
        $this->warnings->warn(
            'role|'.$reason,
            self::WARNING_MESSAGE,
            array_filter([
                'reason' => $reason,
                // Its class only: a message may carry what a person entered
                'exception' => $exception instanceof Throwable ? $exception::class : null,
            ]),
        );
    }
}
