<?php

declare(strict_types=1);

namespace Tests\Feature\Navigation;

use App\Application\Authorization\Services\AssociationMembershipServiceInterface;
use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\Footer\Services\FooterLayoutServiceInterface;
use App\Application\Navigation\Services\MenuServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Application\SiteBlocks\Services\SiteBlockRendererInterface;
use App\Domain\Footer\ValueObjects\FooterBlock;
use App\Domain\Footer\ValueObjects\FooterColumn;
use App\Domain\Footer\ValueObjects\FooterLayout;
use App\Domain\Navigation\Enums\MenuLocation;
use App\Domain\Navigation\Enums\MenuVisibility;
use App\Domain\SiteBlocks\SiteBlockPlacement;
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

    public function test_an_association_member_sees_the_link_in_the_header_and_the_fixed_footer(): void
    {
        $member = $this->member();

        $this->actingAs($member)->get('/')->assertOk()->assertInertia(fn (Assert $page): Assert => $page
            ->where('footer', null)
            ->where('navigation.header.1.label', 'Transparencia')
            ->where('navigation.footer.1.label', 'Transparencia'));
    }

    public function test_an_account_that_is_not_an_association_member_does_not_see_it_in_the_header_or_the_fixed_footer(): void
    {
        $this->actingAs(UserModel::factory()->create())->get('/')->assertOk()->assertInertia(fn (Assert $page): Assert => $page
            ->has('navigation.header', 1)
            ->has('navigation.footer', 1));
    }

    public function test_the_configurable_footer_draws_the_link_only_for_association_members(): void
    {
        $this->useConfigurableFooter();

        $this->actingAs($this->member())->get('/')->assertOk()->assertInertia(fn (Assert $page): Assert => $page
            ->where('footer.columns.0.blocks.0.block.key', 'core.links')
            ->has('footer.columns.0.blocks.0.block.props.items', 2)
            ->where('footer.columns.0.blocks.0.block.props.items.1.label', 'Transparencia'));

        $this->app->forgetScopedInstances();

        $this->actingAs(UserModel::factory()->create())->get('/')->assertOk()->assertInertia(fn (Assert $page): Assert => $page
            ->has('footer.columns.0.blocks.0.block.props.items', 1)
            ->where('footer.columns.0.blocks.0.block.props.items.0.label', 'Inicio'));
    }

    public function test_the_configurable_footer_follows_a_membership_lost_between_two_requests_of_one_process(): void
    {
        $member = $this->member();

        $this->assertSame(['Inicio', 'Transparencia'], $this->footerBlockLabels($member));

        // The block registry is a singleton: nothing a block keeps may outlive the request
        $member->roles()->detach();
        app(AuthorizationServiceInterface::class)->invalidateCacheFor($member);
        $this->app->forgetScopedInstances();

        $this->assertSame(['Inicio'], $this->footerBlockLabels($member));
    }

    public function test_a_guest_does_not_see_the_link(): void
    {
        $this->assertSame(['Inicio'], $this->labels(MenuLocation::Header, null));
        $this->assertSame(['Inicio'], $this->footerBlockLabels(null));
    }

    public function test_an_association_member_who_must_verify_the_email_does_not_see_the_link(): void
    {
        app(SettingsServiceInterface::class)->set('auth_email_verification_required', '1');
        $member = $this->member(UserModel::factory()->unverified()->create());

        $this->assertSame(['Inicio'], $this->labels(MenuLocation::Header, $member));
    }

    public function test_an_association_member_with_an_unverified_email_sees_the_link_when_verification_is_not_required(): void
    {
        app(SettingsServiceInterface::class)->set('auth_email_verification_required', '0');
        $member = $this->member(UserModel::factory()->unverified()->create());

        $this->assertSame(['Inicio', 'Transparencia'], $this->labels(MenuLocation::Header, $member));
    }

    public function test_nobody_sees_the_link_while_the_association_role_setting_holds_a_forbidden_role(): void
    {
        $log = Log::spy();
        $member = $this->member();
        // admin, editor and member are never the association role: roleName() is null
        app(SettingsServiceInterface::class)->set(AssociationMembershipServiceInterface::SETTING_KEY, 'member');

        $this->assertNull(app(AssociationMembershipServiceInterface::class)->roleName());
        $this->assertSame(['Inicio'], $this->labels(MenuLocation::Header, $member));
        $log->shouldHaveReceived('warning')
            ->withArgs(static fn (string $message): bool => str_contains($message, 'association member role setting holds the base role'))
            ->atLeast()->once();
    }

    public function test_nobody_sees_the_link_while_the_configured_association_role_does_not_exist(): void
    {
        $member = $this->member();
        app(SettingsServiceInterface::class)->set(AssociationMembershipServiceInterface::SETTING_KEY, 'inexistente');

        $this->assertSame('inexistente', app(AssociationMembershipServiceInterface::class)->roleName());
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

    /**
     * The links block of the configurable footer, drawn as the footer draws it.
     *
     * @return array<string>
     */
    private function footerBlockLabels(?UserModel $user): array
    {
        $block = app(SiteBlockRendererInterface::class)->resolveBlock('core.links', ['menu' => 'footer_2'], SiteBlockPlacement::Footer, $user);
        $this->assertNotNull($block);

        /** @var list<array{label: string}> $items */
        $items = $block->props['items'];

        return array_map(static fn (array $item): string => $item['label'], $items);
    }

    private function useConfigurableFooter(): void
    {
        app(FooterLayoutServiceInterface::class)->save(FooterLayout::of([
            new FooterColumn([new FooterBlock('core.links', 'Asociación', ['menu' => 'footer_2'])]),
        ]));
    }

    private function member(?UserModel $user = null): UserModel
    {
        $user ??= UserModel::factory()->create();
        $role = RoleModel::query()->firstOrCreate(['name' => 'socio'], ['display_name' => 'Socio']);
        $user->roles()->syncWithoutDetaching([$role->id]);

        return $user;
    }
}
