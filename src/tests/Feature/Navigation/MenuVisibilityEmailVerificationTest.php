<?php

declare(strict_types=1);

namespace Tests\Feature\Navigation;

use App\Application\Navigation\Services\MenuServiceInterface;
use App\Application\Services\EmailVerificationPolicyInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Navigation\Enums\MenuLocation;
use App\Domain\Navigation\Enums\MenuVisibility;
use App\Infrastructure\Navigation\Persistence\Eloquent\Models\MenuItemModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * Links for signed-in people (`authenticated`, `permission`) follow the same rule as
 * EnsureEmailIsVerifiedWhenRequired: an account that must verify its email does not see them yet,
 * since the pages behind them would send it to the verification notice (core#1030).
 */
final class MenuVisibilityEmailVerificationTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(SettingsServiceInterface::class)->set('email_verification_enforced_since', '2026-01-01T00:00:00+00:00');

        MenuItemModel::factory()->create(['location' => MenuLocation::Header, 'label' => 'Todos', 'url' => '/todos', 'route' => null, 'visibility' => MenuVisibility::Public, 'sort_order' => 1]);
        MenuItemModel::factory()->create(['location' => MenuLocation::Header, 'label' => 'Con sesión', 'url' => '/con-sesion', 'route' => null, 'visibility' => MenuVisibility::Authenticated, 'sort_order' => 2]);
        MenuItemModel::factory()->create(['location' => MenuLocation::Header, 'label' => 'Con permiso', 'url' => '/con-permiso', 'route' => null, 'visibility' => MenuVisibility::Permission, 'permissions' => ['admin.access'], 'sort_order' => 3]);
        MenuItemModel::factory()->create(['location' => MenuLocation::Header, 'label' => 'Invitados', 'url' => '/invitados', 'route' => null, 'visibility' => MenuVisibility::Guests, 'sort_order' => 4]);
    }

    public function test_an_account_that_must_verify_sees_only_the_public_links(): void
    {
        $this->requireVerification();

        $this->assertSame(['Todos'], $this->labelsFor(UserModel::factory()->admin()->unverified()->create()));
    }

    public function test_a_verified_account_sees_its_links(): void
    {
        $this->requireVerification();

        $this->assertSame(['Todos', 'Con sesión', 'Con permiso'], $this->labelsFor(UserModel::factory()->admin()->create()));
    }

    public function test_an_unverified_account_sees_its_links_when_the_setting_is_off(): void
    {
        $this->assertSame(['Todos', 'Con sesión', 'Con permiso'], $this->labelsFor(UserModel::factory()->admin()->unverified()->create()));
    }

    public function test_an_unverified_account_created_before_the_cutoff_sees_its_links(): void
    {
        $this->requireVerification();
        $user = UserModel::factory()->admin()->unverified()->create(['created_at' => '2025-06-01 12:00:00']);

        $this->assertSame(['Todos', 'Con sesión', 'Con permiso'], $this->labelsFor($user));
    }

    public function test_the_links_are_hidden_when_the_policy_fails(): void
    {
        $this->app->instance(EmailVerificationPolicyInterface::class, new class implements EmailVerificationPolicyInterface
        {
            public function mustVerify(object $user): bool
            {
                throw new RuntimeException('Settings store unreachable');
            }
        });

        $this->assertSame(['Todos'], $this->labelsFor(UserModel::factory()->admin()->create()));
    }

    public function test_guests_still_see_the_links_for_guests(): void
    {
        $this->requireVerification();

        $this->assertSame(['Todos', 'Invitados'], $this->labelsFor(null));
    }

    private function requireVerification(): void
    {
        app(SettingsServiceInterface::class)->set('auth_email_verification_required', '1');
    }

    /**
     * @return list<string>
     */
    private function labelsFor(?UserModel $user): array
    {
        return array_values(array_map(
            static fn ($item): string => $item->label,
            app(MenuServiceInterface::class)->getHeaderMenu($user),
        ));
    }
}
