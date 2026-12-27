<?php

declare(strict_types=1);

namespace App\Providers;

use App\Application\Authorization\Contracts\AssociationMemberCountProviderInterface;
use App\Application\Authorization\Contracts\AssociationMemberHistoryProviderInterface;
use App\Application\Authorization\Services\AssociationMemberCountInterface;
use App\Application\Authorization\Services\AssociationMemberHistoryInterface;
use App\Application\Authorization\Services\AssociationMembersAmongInterface;
use App\Application\Authorization\Services\AssociationMembershipServiceInterface;
use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\Authorization\Services\MemberRoleServiceInterface;
use App\Application\Authorization\Services\MembersRegisterMemoryInterface;
use App\Application\Authorization\Services\PermissionRegistryInterface;
use App\Application\Authorization\Services\PermissionSyncRunnerInterface;
use App\Application\Authorization\Services\RoleAuditLoggerInterface;
use App\Application\Authorization\Services\RolePermissionGrantsInterface;
use App\Application\Authorization\Services\RoleServiceInterface;
use App\Application\Modules\Services\SingleProviderRegistryInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Authorization\Repositories\PermissionRepositoryInterface;
use App\Domain\Authorization\Repositories\RoleRepositoryInterface;
use App\Domain\Events\AssociationRoleLost;
use App\Domain\Events\TwoFactorRolesPaused;
use App\Domain\Events\UserRestored;
use App\Domain\TwoFactor\Events\TwoFactorAppChanged;
use App\Domain\TwoFactor\Events\TwoFactorDisabled;
use App\Domain\TwoFactor\Events\TwoFactorEnabled;
use App\Domain\TwoFactor\Events\TwoFactorReset;
use App\Infrastructure\Authorization\CorePermissionDefinitions;
use App\Infrastructure\Authorization\Listeners\FollowTwoFactorChanges;
use App\Infrastructure\Authorization\Listeners\NotifyInactiveRoles;
use App\Infrastructure\Authorization\Listeners\NotifyTwoFactorRolesPaused;
use App\Infrastructure\Authorization\Repositories\EloquentPermissionRepository;
use App\Infrastructure\Authorization\Repositories\EloquentRoleRepository;
use App\Infrastructure\Authorization\Services\AssociationMemberCount;
use App\Infrastructure\Authorization\Services\AssociationMemberHistory;
use App\Infrastructure\Authorization\Services\AssociationMemberRoleWarning;
use App\Infrastructure\Authorization\Services\AssociationMembersAmong;
use App\Infrastructure\Authorization\Services\AssociationMembershipService;
use App\Infrastructure\Authorization\Services\AssociationRoleHistory;
use App\Infrastructure\Authorization\Services\AuthorizationCacheVersion;
use App\Infrastructure\Authorization\Services\AuthorizationService;
use App\Infrastructure\Authorization\Services\InactiveRoleHolders;
use App\Infrastructure\Authorization\Services\MemberRoleService;
use App\Infrastructure\Authorization\Services\MembersRegisterMemory;
use App\Infrastructure\Authorization\Services\PermissionRegistry;
use App\Infrastructure\Authorization\Services\ProcessPermissionSyncRunner;
use App\Infrastructure\Authorization\Services\RoleAuditContext;
use App\Infrastructure\Authorization\Services\RoleAuditLogger;
use App\Infrastructure\Authorization\Services\RoleAuditSourceResolver;
use App\Infrastructure\Authorization\Services\RolePermissionGrants;
use App\Infrastructure\Authorization\Services\RoleService;
use App\Infrastructure\Authorization\Services\TwoFactorHolders;
use App\Infrastructure\Modules\SingleProviders\SingleProvider;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AuthorizationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Repository bindings
        $this->app->bind(RoleRepositoryInterface::class, EloquentRoleRepository::class);
        $this->app->bind(PermissionRepositoryInterface::class, EloquentPermissionRepository::class);

        // Service bindings
        $this->app->singleton(AuthorizationServiceInterface::class, AuthorizationService::class);
        // Per request or job: the singleton above must not keep a token across them
        $this->app->scoped(AuthorizationCacheVersion::class);
        // Core#772: counts the two-factor reader's failures per request; remembers who has it off
        $this->app->scoped(TwoFactorHolders::class);
        $this->app->scoped(InactiveRoleHolders::class);
        $this->app->singleton(RoleServiceInterface::class, RoleService::class);
        // A permission key outside "resource.action" fails as its module loads where the author
        // looks (local, tests, module CI); in production it is skipped with a warning (core#402)
        $this->app->singleton(PermissionRegistryInterface::class, fn (Application $app): PermissionRegistry => new PermissionRegistry(
            $app->make(PermissionRepositoryInterface::class),
            rejectsInvalidKeys: $app->environment('local', 'testing'),
        ));
        $this->app->singleton(PermissionSyncRunnerInterface::class, ProcessPermissionSyncRunner::class);
        $this->app->singleton(AssociationMembershipServiceInterface::class, AssociationMembershipService::class);
        // The batched form (core#824), apart so doubles of the interface above keep working
        $this->app->bind(AssociationMembersAmongInterface::class, AssociationMembersAmong::class);
        // How many members there are (core#1017): per request or job, like the providers it builds
        $this->app->scoped(AssociationMemberCountInterface::class, static function (Application $app): AssociationMemberCount {
            $registry = $app->make(SingleProviderRegistryInterface::class);
            $warnings = new DailyWarnings(AssociationMemberCount::WARNING_PREFIX, static fn () => Cache::store());

            return new AssociationMemberCount(
                $app->make(AssociationMembershipServiceInterface::class),
                new SingleProvider(AssociationMemberCountProviderInterface::class, $registry, $app, $warnings, AssociationMemberCount::WARNING_MESSAGE),
                $warnings,
            );
        });
        // Who was a member and how many joined and left (core#1022), bound the same way
        $this->app->scoped(AssociationMemberHistoryInterface::class, static function (Application $app): AssociationMemberHistory {
            $registry = $app->make(SingleProviderRegistryInterface::class);
            $warnings = new DailyWarnings(AssociationMemberHistory::WARNING_PREFIX, static fn () => Cache::store());

            return new AssociationMemberHistory(
                $app->make(AssociationRoleHistory::class),
                new SingleProvider(AssociationMemberHistoryProviderInterface::class, $registry, $app, $warnings, AssociationMemberHistory::WARNING_MESSAGE),
                new SingleProvider(AssociationMemberCountProviderInterface::class, $registry, $app, $warnings, AssociationMemberHistory::WARNING_MESSAGE),
                $app->make(TimezoneServiceInterface::class),
                $warnings,
            );
        });
        // Whether there was a register, for what must not take its absence for a no (core#1260)
        $this->app->bind(MembersRegisterMemoryInterface::class, MembersRegisterMemory::class);
        // Per request or job, so a forbidden association member role is logged once per lifecycle
        $this->app->scoped(AssociationMemberRoleWarning::class);
        $this->app->singleton(MemberRoleServiceInterface::class, MemberRoleService::class);
        $this->app->singleton(RoleAuditLoggerInterface::class, RoleAuditLogger::class);
        $this->app->singleton(RolePermissionGrantsInterface::class, RolePermissionGrants::class);
        // A singleton, not scoped: it counts the running queued jobs, and the worker drops
        // scoped instances when a job starts
        $this->app->singleton(RoleAuditSourceResolver::class);
        // Same reason: actingFor() lasts a whole queued job
        $this->app->singleton(RoleAuditContext::class);
    }

    public function boot(): void
    {
        // The role history tells changes made by a queued job (sync connection included)
        Event::listen(JobProcessing::class, fn () => $this->app->make(RoleAuditSourceResolver::class)->jobStarted());
        Event::listen(
            [JobProcessed::class, JobExceptionOccurred::class],
            fn () => $this->app->make(RoleAuditSourceResolver::class)->jobFinished(),
        );

        Event::listen(AssociationRoleLost::class, [NotifyInactiveRoles::class, 'handle']);

        // Roles that require two-factor authentication (core#772)
        Event::listen(TwoFactorEnabled::class, [FollowTwoFactorChanges::class, 'enabled']);
        Event::listen(TwoFactorDisabled::class, [FollowTwoFactorChanges::class, 'disabled']);
        Event::listen(TwoFactorReset::class, [FollowTwoFactorChanges::class, 'reset']);
        Event::listen(TwoFactorAppChanged::class, [FollowTwoFactorChanges::class, 'appChanged']);
        Event::listen(UserRestored::class, [FollowTwoFactorChanges::class, 'restored']);
        Event::listen(TwoFactorRolesPaused::class, [NotifyTwoFactorRolesPaused::class, 'handle']);

        // Register core permissions in memory (for use in policies and code)
        // The database sync is done by `php artisan permissions:sync` (every deploy), when a
        // module is enabled or updated (PermissionSyncRunnerInterface) and in module:finish-update
        $this->app->booted(function () {
            /** @var PermissionRegistryInterface $registry */
            $registry = $this->app->make(PermissionRegistryInterface::class);
            $registry->registerMany(CorePermissionDefinitions::all());
        });
    }
}
