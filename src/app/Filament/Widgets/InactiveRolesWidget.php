<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Application\Authorization\Services\AssociationMembershipServiceInterface;
use App\Application\Authorization\Services\RoleGrantPolicy;
use App\Application\Services\DashboardWidgetConfigServiceInterface;
use App\Domain\Profiles\PublicName;
use App\Filament\Concerns\ChecksPermissions;
use App\Filament\Resources\UserResource;
use App\Filament\Support\NarrowTable;
use App\Infrastructure\Authorization\Services\InactiveRoleHolders;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * Accounts holding roles that are inactive for them: roles that need association membership
 * while they are not members, and roles that need two-factor authentication while they have it
 * off (core#772). Each role says why. Shown only to someone who could grant at least one of
 * those roles; the paused roles of people they could not grant stay out.
 */
class InactiveRolesWidget extends TableWidget
{
    use ChecksPermissions;

    protected static ?int $sort = 12;

    protected int|string|array $columnSpan = 'full';

    /**
     * Whether the dashboard has it when it is loaded: with none they could grant there is nothing to show
     */
    public static function canView(): bool
    {
        $actor = Auth::user();

        if ($actor === null || ! self::maySettleRoles()) {
            return false;
        }

        $holders = app(InactiveRoleHolders::class);
        $associationRole = app(AssociationMembershipServiceInterface::class)->roleName();

        // Cheap check first: nobody holds an inactive role, nothing to show
        if (! $holders->query($associationRole)->exists() && $holders->withoutTwoFactorIds() === []) {
            return false;
        }

        $grantable = self::grantableInactiveRoleNames($actor);

        return $grantable !== []
            && self::holdersQuery($associationRole, $grantable)->exists();
    }

    /**
     * Filament asks canView() again at every request of the widget. Once it is on the page only the
     * permission counts: when the last one is settled meanwhile, the table is empty, not
     * forbidden. Which roles they could grant is not part of it: none is left once no role has a
     * requirement.
     */
    #[Unexposed]
    public function bootCanAuthorizeAccess(): void
    {
        abort_unless(self::maySettleRoles(), 403);
    }

    public function getTableHeading(): string
    {
        return __('filament.users.inactiveWidget.heading');
    }

    public function table(Table $table): Table
    {
        $limit = app(DashboardWidgetConfigServiceInterface::class)
            ->getLimit(static::class, 5);
        $associationRole = app(AssociationMembershipServiceInterface::class)->roleName();
        $actor = Auth::user();
        $grantable = $actor === null || ! self::maySettleRoles() ? [] : self::grantableInactiveRoleNames($actor);
        // Read once per render, on first use: every row asks
        $withoutTwoFactor = null;
        $lacksTwoFactor = static function (UserModel $record) use (&$withoutTwoFactor): bool {
            $withoutTwoFactor ??= array_flip(array_map(strtolower(...), app(InactiveRoleHolders::class)->withoutTwoFactorIds()));

            return isset($withoutTwoFactor[strtolower((string) $record->getKey())]);
        };

        return $table
            ->query(
                self::holdersQuery($associationRole, $grantable)
                    ->with('roles')
                    ->orderBy('users.name')
                    ->limit($limit)
            )
            ->columns([
                TextColumn::make('display_name')
                    ->label(__('filament.users.inactiveWidget.person'))
                    ->state(static fn (UserModel $record): string => PublicName::orAccountName($record->display_name, $record->name))
                    ->url(static fn (UserModel $record): ?string => UserResource::canEdit($record)
                        ? UserResource::getUrl('edit', ['record' => $record])
                        : null)
                    ->wrap()
                    ->extraAttributes(['class' => NarrowTable::NAME]),
                TextColumn::make('inactive_roles')
                    ->label(__('filament.users.inactiveWidget.roles'))
                    ->state(static function (UserModel $record) use ($grantable, $associationRole, $lacksTwoFactor): array {
                        $isMember = $associationRole !== null && $record->roles->contains('name', $associationRole);
                        $lacks = $lacksTwoFactor($record);
                        $states = [];

                        foreach ($record->roles as $role) {
                            if (! in_array($role->name, $grantable, true)) {
                                continue;
                            }

                            $reason = match (true) {
                                $role->requires_association_member && ! $isMember => 'membership',
                                $role->requires_two_factor && $lacks => 'two_factor',
                                default => null,
                            };

                            if ($reason !== null) {
                                $states[] = (string) __('filament.users.inactiveWidget.reasons.'.$reason, ['role' => $role->display_name]);
                            }
                        }

                        return $states;
                    })
                    ->badge()
                    ->color('gray')
                    ->wrap()
                    ->extraAttributes(['class' => NarrowTable::BADGES]),
            ])
            ->emptyStateHeading(__('filament.users.inactiveWidget.empty'))
            ->emptyStateIcon('heroicon-o-check-circle')
            ->paginated(false);
    }

    /**
     * Seeing users and giving roles: without the second nobody could grant any
     */
    private static function maySettleRoles(): bool
    {
        return UserResource::canViewAny() && self::userCan(RoleGrantPolicy::ASSIGN_ROLES_PERMISSION);
    }

    /**
     * Names of the roles that need membership or two-factor authentication and the actor could grant.
     *
     * @return list<string>
     */
    private static function grantableInactiveRoleNames(object $actor): array
    {
        $policy = app(RoleGrantPolicy::class);

        /** @var list<string> $names */
        $names = RoleModel::query()
            ->where(static fn (Builder $roles): Builder => $roles
                ->where('requires_association_member', true)
                ->orWhere('requires_two_factor', true))
            ->pluck('name')
            ->filter(static fn (string $name): bool => $policy->canGrant($actor, $name))
            ->values()
            ->all();

        return $names;
    }

    /**
     * Holders of a grantable role that is inactive for them, for either reason.
     *
     * @param  list<string>  $grantable
     * @return Builder<UserModel>
     */
    private static function holdersQuery(?string $associationRole, array $grantable): Builder
    {
        $holders = app(InactiveRoleHolders::class);
        $notMembers = $holders->query($associationRole)
            ->whereHas('roles', static function (Builder $roles) use ($grantable): void {
                $roles->where('requires_association_member', true)->whereIn('name', $grantable);
            })
            ->select('users.id');

        return UserModel::query()
            ->whereNull('anonymized_at')
            ->where(static fn (Builder $query): Builder => $query
                ->whereIn('users.id', $notMembers)
                ->orWhereIn('users.id', $holders->withoutTwoFactorIds($grantable)));
    }
}
