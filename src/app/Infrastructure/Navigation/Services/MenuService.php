<?php

declare(strict_types=1);

namespace App\Infrastructure\Navigation\Services;

use App\Application\Authorization\Services\AssociationMembershipServiceInterface;
use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\Navigation\DTOs\MenuItemDTO;
use App\Application\Navigation\Services\MenuItemHrefResolverInterface;
use App\Application\Navigation\Services\MenuServiceInterface;
use App\Application\Services\EmailVerificationPolicyInterface;
use App\Domain\Navigation\Entities\MenuItem;
use App\Domain\Navigation\Enums\LegalLinkObstacle;
use App\Domain\Navigation\Enums\LinkTarget;
use App\Domain\Navigation\Enums\MenuLocation;
use App\Domain\Navigation\Enums\MenuVisibility;
use App\Domain\Navigation\Repositories\MenuItemRepositoryInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Bound scoped: each menu is read once per request and person, however many times the page asks for it
 * (the header, the fixed footer, several links blocks of the configurable footer).
 */
final class MenuService implements MenuServiceInterface
{
    /** @var array<string, array<MenuItemDTO>> Location and person => items, for this request */
    private array $menus = [];

    /** @var array<string, bool> Person => whether they see links for association members, for this request */
    private array $members = [];

    /** @var array<string, bool> Person => whether they may use the pages for signed-in people, for this request */
    private array $mayUseAccountPages = [];

    /** Whether links with unknown values were already looked at for this request */
    private bool $unknownValuesReported = false;

    public function __construct(
        private readonly MenuItemRepositoryInterface $repository,
        private readonly AuthorizationServiceInterface $authService,
        private readonly MenuItemHrefResolverInterface $hrefResolver,
        private readonly EmailVerificationPolicyInterface $emailVerification,
        private readonly AssociationMembershipServiceInterface $membership,
        private readonly LoggerInterface $logger,
        private readonly LegalMenuLinks $legalLinks,
    ) {}

    public function getHeaderMenu(?Authenticatable $user): array
    {
        return $this->getMenuForLocation(MenuLocation::Header, $user);
    }

    public function getFooterMenu(?Authenticatable $user): array
    {
        return $this->getMenuForLocation(MenuLocation::Footer, $user);
    }

    public function getMenu(MenuLocation $location, ?Authenticatable $user): array
    {
        return $this->getMenuForLocation($location, $user);
    }

    public function userCanSeeItem(?Authenticatable $user, string $visibility, array $permissions): bool
    {
        $visibilityEnum = MenuVisibility::tryFrom($visibility);

        // A value this version does not know (written by a newer one, or by hand) hides the link
        if ($visibilityEnum === null) {
            return false;
        }

        return match ($visibilityEnum) {
            MenuVisibility::Public => true,
            MenuVisibility::Authenticated => $user instanceof Authenticatable && $this->mayUseAccountPages($user),
            MenuVisibility::Guests => ! $user instanceof Authenticatable,
            MenuVisibility::Members => $user instanceof Authenticatable && $this->seesMembersLinks($user),
            MenuVisibility::Permission => $user instanceof Authenticatable
                && $this->mayUseAccountPages($user)
                && $this->userHasAnyPermission($user, $permissions),
        };
    }

    /**
     * The rule EnsureEmailIsVerifiedWhenRequired applies to the pages behind links for signed-in
     * people (core#1030): an account that must verify its email first is sent to the notice, so it
     * does not see them yet. Asked once per person and request; fails closed: a policy that throws
     * hides these links, never the whole menu.
     */
    private function mayUseAccountPages(Authenticatable $user): bool
    {
        $key = (string) $user->getAuthIdentifier();

        if (array_key_exists($key, $this->mayUseAccountPages)) {
            return $this->mayUseAccountPages[$key];
        }

        try {
            $mayUse = ! $this->emailVerification->mustVerify($user);
        } catch (Throwable $e) {
            $this->reportCheckFailed(
                'menu:verification-check-failed',
                'Menu links for signed-in people left out: the email verification check failed',
                $user,
                $e,
            );
            $mayUse = false;
        }

        return $this->mayUseAccountPages[$key] = $mayUse;
    }

    /**
     * An association member who need not verify the email. Asked once per person and request,
     * and fails closed: a check that throws hides these links alone, never the whole menu.
     */
    private function seesMembersLinks(Authenticatable $user): bool
    {
        $key = (string) $user->getAuthIdentifier();

        if (array_key_exists($key, $this->members)) {
            return $this->members[$key];
        }

        if (! $this->mayUseAccountPages($user)) {
            return $this->members[$key] = false;
        }

        try {
            $sees = $this->membership->isAssociationMember($user);
        } catch (Throwable $e) {
            $this->reportCheckFailed(
                'menu:members-check-failed',
                'Menu links for association members left out: the membership check failed',
                $user,
                $e,
            );
            $sees = false;
        }

        return $this->members[$key] = $sees;
    }

    /**
     * Links holding a value this version does not know: one warning an hour that names them all, whichever
     * menu was asked for first. Without a cache, once per request.
     */
    private function reportUnknownValues(): void
    {
        if ($this->unknownValuesReported) {
            return;
        }

        $this->unknownValuesReported = true;

        if (! $this->isFirstInAnHour('menu:unknown-values')) {
            return;
        }

        try {
            $links = [];

            foreach ($this->repository->allActive() as $item) {
                if ($item->unknownValues() !== []) {
                    $links[] = ['id' => $item->id()->value, 'module' => $item->module(), 'columns' => $item->unknownValues()];
                }
            }

            $this->logger->warning('Menu links hold values this version does not know: hidden when it is their visibility or location', [
                'links' => $links,
            ]);
        } catch (Throwable) {
            // Reporting must never cost the menu
        }
    }

    /**
     * True too when the cache cannot answer: it may be what failed.
     */
    private function isFirstInAnHour(string $key): bool
    {
        try {
            return Cache::add($key, true, now()->addHour());
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * Once an hour per check, whoever is visiting: a broken check fails for everybody on every page.
     * Without a cache it still warns (the per-person memo keeps it to once per request).
     */
    private function reportCheckFailed(string $onceAnHourKey, string $message, Authenticatable $user, Throwable $e): void
    {
        if (! $this->isFirstInAnHour($onceAnHourKey)) {
            return;
        }

        $this->logger->warning($message, [
            'user_id' => $user->getAuthIdentifier(),
            'exception' => $e::class,
        ]);
    }

    /**
     * @return array<MenuItemDTO>
     */
    private function getMenuForLocation(MenuLocation $location, ?Authenticatable $user): array
    {
        $memo = $location->value.'|'.($user instanceof Authenticatable ? 'user:'.$user->getAuthIdentifier() : 'guest');

        return $this->menus[$memo] ??= $this->filterAndTransformItems(
            $this->repository->findActiveByLocationWithChildren($location),
            $user,
        );
    }

    /**
     * @param  array<MenuItem>  $items
     * @return array<MenuItemDTO>
     */
    private function filterAndTransformItems(array $items, ?Authenticatable $user): array
    {
        $result = [];

        foreach ($items as $item) {
            if ($item->unknownValues() !== []) {
                $this->reportUnknownValues();
            }

            $visibility = $item->visibility();

            // Written by a newer version, or by hand: who may see it is not known, so nobody does (core#1035)
            if (! $visibility instanceof MenuVisibility || ! $item->location() instanceof MenuLocation) {
                continue;
            }

            if (! $this->userCanSeeItem($user, $visibility->value, $item->permissions())) {
                continue;
            }

            // A link to a module that is not loaded is skipped, never the whole menu
            $href = $this->hrefResolver->resolve($item);
            if ($href === null) {
                $this->reportLeftOut($item);

                continue;
            }

            $children = $this->filterAndTransformItems($item->children(), $user);

            // The legal page it leads to is not published (core#1369): the links under it stay. In the header
            // it is only the button that opens them; a footer draws every entry as a link, so they take its place
            if ($this->legalLinks->obstacleFor($item->url(), $item->route(), $item->routeParams()) instanceof LegalLinkObstacle) {
                if ($children === [] || $item->location() !== MenuLocation::Header) {
                    array_push($result, ...$children);

                    continue;
                }

                $href = '#';
            }

            // A parent that only groups links (no URL or route of its own) and lost all of
            // them would render as a dead "#" link
            if ($children === [] && $item->children() !== [] && $href === '#') {
                continue;
            }

            $result[] = new MenuItemDTO(
                id: $item->id()->value,
                label: $item->label(),
                href: $href,
                target: ($item->target() ?? LinkTarget::Self)->value,
                icon: $item->icon(),
                children: $children,
                isActive: $item->isActive(),
                key: MenuItemDTO::keyFor($item->module(), $item->route()),
            );
        }

        return $result;
    }

    /**
     * Once an hour per item, not per request: a tenant with four links to a module that is
     * not loaded would otherwise log four lines on every page view.
     */
    private function reportLeftOut(MenuItem $item): void
    {
        try {
            if (Cache::add('menu:left-out:'.$item->id()->value, true, now()->addHour())) {
                Log::warning('Menu item left out: its route is not registered or lacks parameters', [
                    'id' => $item->id()->value,
                    'label' => $item->label(),
                    'route' => $item->route(),
                    'module' => $item->module(),
                ]);
            }
        } catch (Throwable) {
            // Reporting must never cost the menu
        }
    }

    /**
     * @param  array<string>  $permissions
     */
    private function userHasAnyPermission(Authenticatable $user, array $permissions): bool
    {
        if ($permissions === []) {
            return true;
        }

        return $this->authService->canAny($user, $permissions);
    }
}
