<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Navigation\Services;

use App\Application\Authorization\Services\AssociationMembershipServiceInterface;
use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\Navigation\Services\MenuItemHrefResolverInterface;
use App\Application\Services\EmailVerificationPolicyInterface;
use App\Application\Services\LegalPageServiceInterface;
use App\Domain\Navigation\Entities\MenuItem;
use App\Domain\Navigation\Enums\LinkTarget;
use App\Domain\Navigation\Enums\MenuLocation;
use App\Domain\Navigation\Enums\MenuVisibility;
use App\Domain\Navigation\Repositories\MenuItemRepositoryInterface;
use App\Domain\Navigation\ValueObjects\MenuItemId;
use App\Infrastructure\Legal\PublishedLegalPages;
use App\Infrastructure\Navigation\Services\LegalMenuLinks;
use App\Infrastructure\Navigation\Services\MenuService;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Tests\TestCase;

/**
 * Who sees each link of the public menus (header, fixed footer and the configurable footer's links blocks).
 */
final class MenuServiceTest extends TestCase
{
    private EmailVerificationPolicyInterface&MockInterface $emailVerification;

    private AssociationMembershipServiceInterface&MockInterface $membership;

    private AuthorizationServiceInterface&MockInterface $authorization;

    private LoggerInterface&MockInterface $logger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->emailVerification = Mockery::mock(EmailVerificationPolicyInterface::class);
        $this->emailVerification->allows('mustVerify')->andReturnFalse()->byDefault();
        $this->membership = Mockery::mock(AssociationMembershipServiceInterface::class);
        $this->authorization = Mockery::mock(AuthorizationServiceInterface::class);
        $this->logger = Mockery::spy(LoggerInterface::class);
    }

    public function test_an_association_member_sees_a_members_link(): void
    {
        $this->membership->allows('isAssociationMember')->andReturnTrue();

        $this->assertSame(['Socios', 'Inicio'], $this->labels($this->user()));
    }

    public function test_an_account_that_is_not_an_association_member_does_not_see_a_members_link(): void
    {
        $this->membership->allows('isAssociationMember')->andReturnFalse();

        $this->assertSame(['Inicio'], $this->labels($this->user()));
    }

    public function test_a_guest_does_not_see_a_members_link(): void
    {
        $this->membership->shouldNotReceive('isAssociationMember');

        $this->assertSame(['Inicio'], $this->labels(null));
    }

    public function test_an_association_member_who_must_verify_the_email_does_not_see_a_members_link(): void
    {
        $this->emailVerification->allows('mustVerify')->andReturnTrue();
        $this->membership->allows('isAssociationMember')->andReturnTrue();

        $this->assertSame(['Inicio'], $this->labels($this->user()));
    }

    public function test_a_failing_membership_check_hides_only_the_members_link_and_is_logged_once(): void
    {
        $user = $this->user();
        $this->membership->allows('isAssociationMember')->andThrow(new RuntimeException('cache down: secret detail'));

        $service = $this->service([
            $this->item('Socios', MenuVisibility::Members),
            $this->item('Inicio', MenuVisibility::Public),
            $this->item('Actas', MenuVisibility::Members),
        ]);

        $this->assertSame(['Inicio'], array_map(static fn ($item): string => $item->label, $service->getHeaderMenu($user)));
        $this->logger->shouldHaveReceived('warning')
            ->withArgs(static fn (string $message, array $context): bool => $context === ['user_id' => $user->id, 'exception' => RuntimeException::class])
            ->once();
    }

    public function test_a_failing_email_verification_check_hides_the_members_link(): void
    {
        $user = $this->user();
        $this->emailVerification->allows('mustVerify')->andThrow(new RuntimeException('settings unreadable'));
        $this->membership->allows('isAssociationMember')->andReturnTrue();

        $this->assertSame(['Inicio'], $this->labels($user));
        $this->logger->shouldHaveReceived('warning')
            ->withArgs(static fn (string $message, array $context): bool => $context === ['user_id' => $user->id, 'exception' => RuntimeException::class])
            ->once();
    }

    public function test_a_failing_check_is_logged_once_an_hour_however_many_requests_and_people(): void
    {
        $this->membership->allows('isAssociationMember')->andThrow(new RuntimeException('cache down'));
        $other = new UserModel;
        $other->id = '0193a8d2-1b2c-7d3e-8f40-cba987654321';

        // A new service per request, as the scoped binding gives
        $this->assertSame(['Inicio'], $this->labels($this->user()));
        $this->assertSame(['Inicio'], $this->labels($this->user()));
        $this->assertSame(['Inicio'], $this->labels($other));

        $this->logger->shouldHaveReceived('warning')->once();

        $this->travel(61)->minutes();
        $this->assertSame(['Inicio'], $this->labels($other));

        $this->logger->shouldHaveReceived('warning')->twice();
    }

    public function test_a_failing_check_is_still_logged_when_the_cache_is_unreachable(): void
    {
        Cache::shouldReceive('add')->andThrow(new RuntimeException('cache down'));
        $this->membership->allows('isAssociationMember')->andThrow(new RuntimeException('cache down'));

        $this->assertSame(['Inicio'], $this->labels($this->user()));

        $this->logger->shouldHaveReceived('warning')->once();
    }

    public function test_the_membership_is_asked_once_per_person_and_request(): void
    {
        $user = $this->user();
        $this->membership->expects('isAssociationMember')->once()->andReturnTrue();

        $service = $this->service([
            $this->item('Socios', MenuVisibility::Members),
            $this->item('Actas', MenuVisibility::Members),
        ]);

        $this->assertTrue($service->userCanSeeItem($user, MenuVisibility::Members->value, []));
        $this->assertSame(['Socios', 'Actas'], array_map(static fn ($item): string => $item->label, $service->getHeaderMenu($user)));
    }

    #[DataProvider('unknownVisibilities')]
    public function test_an_unknown_visibility_is_hidden_from_everybody(string $visibility): void
    {
        $service = $this->service([]);

        $this->assertFalse($service->userCanSeeItem(null, $visibility, []));
        $this->assertFalse($service->userCanSeeItem($this->user(), $visibility, []));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unknownVisibilities(): array
    {
        return [
            'a value of a newer version' => ['staff'],
            'empty' => [''],
            'another case' => ['PUBLIC'],
        ];
    }

    public function test_the_other_visibilities_keep_their_rules(): void
    {
        $user = $this->user();
        $this->authorization->allows('canAny')->with($user, ['events.create'])->andReturnTrue();
        $service = $this->service([]);

        $this->assertTrue($service->userCanSeeItem(null, MenuVisibility::Public->value, []));
        $this->assertTrue($service->userCanSeeItem($user, MenuVisibility::Public->value, []));
        $this->assertFalse($service->userCanSeeItem(null, MenuVisibility::Authenticated->value, []));
        $this->assertTrue($service->userCanSeeItem($user, MenuVisibility::Authenticated->value, []));
        $this->assertTrue($service->userCanSeeItem(null, MenuVisibility::Guests->value, []));
        $this->assertFalse($service->userCanSeeItem($user, MenuVisibility::Guests->value, []));
        $this->assertFalse($service->userCanSeeItem(null, MenuVisibility::Permission->value, ['events.create']));
        $this->assertTrue($service->userCanSeeItem($user, MenuVisibility::Permission->value, ['events.create']));
    }

    public function test_an_unknown_stored_visibility_is_logged_once_per_request_when_the_cache_is_unreachable(): void
    {
        Cache::shouldReceive('add')->andThrow(new RuntimeException('cache down'));
        $service = $this->service([
            $this->item('Personal', null),
            $this->item('Inicio', MenuVisibility::Public),
            $this->item('Equipo', null),
        ]);

        $this->assertSame(['Inicio'], array_map(static fn ($item): string => $item->label, $service->getHeaderMenu(null)));
        $this->assertSame(['Inicio'], array_map(static fn ($item): string => $item->label, $service->getHeaderMenu($this->user())));

        $this->logger->shouldHaveReceived('warning')
            ->withArgs(static fn (string $message, array $context): bool => array_column($context['links'], 'columns') === [['visibility'], ['visibility']])
            ->once();
    }

    /**
     * @return array<string>
     */
    private function labels(?UserModel $user): array
    {
        $service = $this->service([
            $this->item('Socios', MenuVisibility::Members),
            $this->item('Inicio', MenuVisibility::Public),
        ]);

        return array_map(static fn ($item): string => $item->label, $service->getHeaderMenu($user));
    }

    /**
     * @param  list<MenuItem>  $items
     */
    private function service(array $items): MenuService
    {
        $repository = Mockery::mock(MenuItemRepositoryInterface::class);
        $repository->allows('findActiveByLocationWithChildren')->with(MenuLocation::Header)->andReturn($items);
        $repository->allows('allActive')->andReturn($items);
        $hrefResolver = Mockery::mock(MenuItemHrefResolverInterface::class);
        $hrefResolver->allows('resolve')->andReturn('/enlace');

        $legalPages = Mockery::mock(LegalPageServiceInterface::class);
        $legalPages->allows('isValidSlug')->andReturnFalse();

        return new MenuService(
            $repository,
            $this->authorization,
            $hrefResolver,
            $this->emailVerification,
            $this->membership,
            $this->logger,
            new LegalMenuLinks($legalPages, new PublishedLegalPages($legalPages)),
        );
    }

    private function user(): UserModel
    {
        $user = new UserModel;
        $user->id = '0193a8d2-1b2c-7d3e-8f40-123456789abc';

        return $user;
    }

    private function item(string $label, ?MenuVisibility $visibility): MenuItem
    {
        return new MenuItem(
            id: MenuItemId::generate(),
            location: MenuLocation::Header,
            parentId: null,
            label: $label,
            url: '/enlace',
            route: null,
            routeParams: [],
            icon: null,
            target: LinkTarget::Self,
            visibility: $visibility,
            permissions: [],
            sortOrder: 0,
            isActive: true,
            module: null,
        );
    }
}
