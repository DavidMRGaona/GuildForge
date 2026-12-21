<?php

declare(strict_types=1);

namespace Tests\Feature\Navigation;

use App\Application\Authorization\Services\AssociationMembershipServiceInterface;
use App\Application\Navigation\Services\MenuServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Navigation\Enums\MenuLocation;
use App\Domain\Navigation\Enums\MenuVisibility;
use App\Infrastructure\Navigation\Persistence\Eloquent\Models\MenuItemModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Links for association members only (core#1016), with the real membership and email
 * verification rules, in every menu that goes through MenuService.
 */
final class MembersMenuLinksTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([MenuLocation::Header, MenuLocation::Footer, MenuLocation::Footer2] as $location) {
            MenuItemModel::factory()->create(['location' => $location, 'label' => 'Inicio', 'url' => '/', 'route' => null, 'sort_order' => 1]);
            MenuItemModel::factory()->create([
                'location' => $location,
                'label' => 'Transparencia',
                'url' => '/transparencia',
                'route' => null,
                'visibility' => MenuVisibility::Members,
                'sort_order' => 2,
            ]);
        }
    }

    public function test_an_association_member_sees_the_link_in_the_header_and_every_footer_menu(): void
    {
        $member = $this->member();

        $this->assertSame(['Inicio', 'Transparencia'], $this->labels(MenuLocation::Header, $member));
        $this->assertSame(['Inicio', 'Transparencia'], $this->labels(MenuLocation::Footer, $member));
        $this->assertSame(['Inicio', 'Transparencia'], $this->labels(MenuLocation::Footer2, $member));
    }

    public function test_the_page_navigation_carries_the_link_only_for_association_members(): void
    {
        $this->actingAs($this->member())->get('/')->assertOk()->assertInertia(
            fn (Assert $page): Assert => $page->where('navigation.header.1.label', 'Transparencia'),
        );

        $this->app->forgetScopedInstances();

        $this->actingAs(UserModel::factory()->create())->get('/')->assertOk()->assertInertia(
            fn (Assert $page): Assert => $page->has('navigation.header', 1),
        );
    }

    public function test_an_account_that_is_not_an_association_member_does_not_see_the_link(): void
    {
        $this->assertSame(['Inicio'], $this->labels(MenuLocation::Header, UserModel::factory()->create()));
    }

    public function test_a_guest_does_not_see_the_link(): void
    {
        $this->assertSame(['Inicio'], $this->labels(MenuLocation::Header, null));
        $this->assertSame(['Inicio'], $this->labels(MenuLocation::Footer2, null));
    }

    public function test_an_association_member_who_must_verify_the_email_does_not_see_the_link(): void
    {
        app(SettingsServiceInterface::class)->set('auth_email_verification_required', '1');
        $member = $this->member(UserModel::factory()->unverified()->create());

        $this->assertSame(['Inicio'], $this->labels(MenuLocation::Header, $member));
    }

    public function test_nobody_sees_the_link_while_the_association_role_is_not_configured(): void
    {
        Log::spy();
        $member = $this->member();
        // A base role in the setting leaves the association without a role: roleName() is null
        app(SettingsServiceInterface::class)->set(AssociationMembershipServiceInterface::SETTING_KEY, 'member');

        $this->assertNull(app(AssociationMembershipServiceInterface::class)->roleName());
        $this->assertSame(['Inicio'], $this->labels(MenuLocation::Header, $member));
    }

    /**
     * @return array<string>
     */
    private function labels(MenuLocation $location, ?UserModel $user): array
    {
        $this->app->forgetScopedInstances();

        return array_map(static fn ($item): string => $item->label, app(MenuServiceInterface::class)->getMenu($location, $user));
    }

    private function member(?UserModel $user = null): UserModel
    {
        $user ??= UserModel::factory()->create();
        $role = RoleModel::query()->firstOrCreate(['name' => 'socio'], ['display_name' => 'Socio']);
        $user->roles()->syncWithoutDetaching([$role->id]);

        return $user;
    }
}
