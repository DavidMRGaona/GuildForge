<?php

declare(strict_types=1);

namespace App\Infrastructure\Authorization\Services;

use App\Application\Authorization\Contracts\AssociationMemberCountProviderInterface;
use App\Application\Authorization\DTOs\AssociationMemberCountDTO;
use App\Application\Authorization\Services\AssociationMemberCountInterface;
use App\Application\Authorization\Services\AssociationMembershipServiceInterface;
use App\Domain\Authorization\Enums\AssociationMemberCountSource;
use App\Domain\Authorization\Exceptions\AssociationMemberCountUnavailableException;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Support\DailyWarnings;
use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/**
 * Counts the association members now (core#1017). With a provider, its figure; a provider that
 * fails never falls back to the role, since the two figures differ (the register counts members
 * without an account). Without one, the configured role's holders in one query: the related
 * accounts' global scopes leave out deactivated accounts and bots, and anonymized ones are left
 * out here.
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

    /**
     * @param  Closure(): list<string>  $providers  the provider classes modules registered
     */
    public function __construct(
        private AssociationMembershipServiceInterface $membership,
        private Container $container,
        private DailyWarnings $warnings,
        private Closure $providers,
    ) {}

    public function current(): AssociationMemberCountDTO
    {
        $providers = ($this->providers)();

        if (count($providers) > 1) {
            $this->warn('several_providers', implode(', ', $providers));

            throw AssociationMemberCountUnavailableException::severalProviders();
        }

        if ($providers !== []) {
            return AssociationMemberCountDTO::counted($this->ask($providers[0]), AssociationMemberCountSource::Register);
        }

        return $this->countHolders();
    }

    /**
     * @return int<0, max>
     */
    private function ask(string $class): int
    {
        try {
            $provider = $this->container->make($class);
        } catch (Throwable $exception) {
            $this->warn('unbuildable', $class, $exception);

            throw AssociationMemberCountUnavailableException::providerFailed();
        }

        if (! $provider instanceof AssociationMemberCountProviderInterface) {
            $this->warn('not_a_provider', $class);

            throw AssociationMemberCountUnavailableException::providerFailed();
        }

        try {
            $count = $provider->currentCount();
        } catch (Throwable $exception) {
            $this->warn('threw', $class, $exception);

            throw AssociationMemberCountUnavailableException::providerFailed();
        }

        // @phpstan-ignore smaller.alwaysFalse (what a provider breaking the contract could answer)
        if ($count < 0) {
            $this->warn('broke_contract', $class);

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
            $this->warn('members_unreadable', null, $exception);

            throw AssociationMemberCountUnavailableException::membersUnreadable();
        }

        // A forbidden setting or a role that does not exist: nobody is a member, and that is not a 0
        if (! $role instanceof RoleModel) {
            return AssociationMemberCountDTO::notConfigured();
        }

        if ($role->requires_two_factor) {
            $this->warn('role_requires_two_factor');

            throw AssociationMemberCountUnavailableException::roleRequiresTwoFactor();
        }

        return AssociationMemberCountDTO::counted(
            max(0, (int) $role->getAttribute('holders_count')),
            AssociationMemberCountSource::Role,
        );
    }

    private function warn(string $reason, ?string $provider = null, ?Throwable $exception = null): void
    {
        $this->warnings->warn(
            ($provider ?? 'role').'|'.$reason,
            'The association members could not be counted',
            array_filter([
                'provider' => $provider,
                'reason' => $reason,
                // Its class only: a message may carry what a person entered
                'exception' => $exception instanceof Throwable ? $exception::class : null,
            ]),
        );
    }
}
