<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Services;

use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\Authorization\Services\RoleAuditLoggerInterface;
use App\Application\Calendar\Services\CalendarFeedTokenServiceInterface;
use App\Application\DTOs\AnonymizeUserDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasuresResultDTO;
use App\Application\PersonalData\Services\DataExportsInterface;
use App\Application\PersonalData\Services\PersonalDataReaderInterface;
use App\Application\Proposals\Services\ProposalServiceInterface;
use App\Application\Services\UserModelQueryServiceInterface;
use App\Application\Services\UserServiceInterface;
use App\Application\WebPush\Services\WebPushPreferenceServiceInterface;
use App\Application\WebPush\Services\WebPushSubscriptionServiceInterface;
use App\Domain\Exceptions\UserNotFoundException;
use App\Domain\PersonalData\Exceptions\PersonalDataErasureFailedException;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Services\UserService;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

final class UserServiceTest extends TestCase
{
    // The account row is held first (core#1057); everything else is a double
    use LazilyRefreshDatabase;

    private UserServiceInterface $service;

    private UserModelQueryServiceInterface&MockInterface $userModelQuery;

    private AuthorizationServiceInterface&MockInterface $authService;

    private RoleAuditLoggerInterface&MockInterface $audit;

    private CalendarFeedTokenServiceInterface&MockInterface $calendarFeedTokens;

    private ProposalServiceInterface&MockInterface $proposals;

    private PersonalDataReaderInterface&MockInterface $personalData;

    protected function setUp(): void
    {
        parent::setUp();

        $this->userModelQuery = Mockery::mock(UserModelQueryServiceInterface::class);
        $this->authService = Mockery::mock(AuthorizationServiceInterface::class);
        $this->audit = Mockery::mock(RoleAuditLoggerInterface::class);
        $this->calendarFeedTokens = Mockery::mock(CalendarFeedTokenServiceInterface::class);
        $this->proposals = Mockery::mock(ProposalServiceInterface::class);
        $this->proposals->shouldReceive('deleteUnpublishedOf')->byDefault()->andReturn(0);
        $this->personalData = Mockery::mock(PersonalDataReaderInterface::class);
        // Listeners of UserAnonymized (core#803, core#804, core#1058)
        $dataExports = Mockery::mock(DataExportsInterface::class);
        $dataExports->shouldReceive('forget');
        $this->app->instance(DataExportsInterface::class, $dataExports);
        $pushSubscriptions = Mockery::mock(WebPushSubscriptionServiceInterface::class);
        $pushSubscriptions->shouldReceive('forgetUser');
        $this->app->instance(WebPushSubscriptionServiceInterface::class, $pushSubscriptions);
        $pushPreferences = Mockery::mock(WebPushPreferenceServiceInterface::class);
        $pushPreferences->shouldReceive('forgetUser');
        $this->app->instance(WebPushPreferenceServiceInterface::class, $pushPreferences);

        $this->service = new UserService(
            $this->userModelQuery,
            $this->authService,
            $this->audit,
            $this->calendarFeedTokens,
            $this->proposals,
            $this->personalData,
        );
    }

    public function test_it_returns_true_when_user_can_access_panel_with_admin_permission(): void
    {
        $userId = UserId::generate();
        $userModel = Mockery::mock(UserModel::class);

        $this->userModelQuery
            ->shouldReceive('findModelById')
            ->once()
            ->with(Mockery::on(fn ($arg) => $arg->value() === $userId->value()))
            ->andReturn($userModel);

        $this->authService
            ->shouldReceive('can')
            ->once()
            ->with($userModel, 'admin.access')
            ->andReturn(true);

        $result = $this->service->canAccessPanel($userId->value());

        $this->assertTrue($result);
    }

    public function test_it_returns_false_when_user_cannot_access_panel(): void
    {
        $userId = UserId::generate();
        $userModel = Mockery::mock(UserModel::class);

        $this->userModelQuery
            ->shouldReceive('findModelById')
            ->once()
            ->with(Mockery::on(fn ($arg) => $arg->value() === $userId->value()))
            ->andReturn($userModel);

        $this->authService
            ->shouldReceive('can')
            ->once()
            ->with($userModel, 'admin.access')
            ->andReturn(false);

        $result = $this->service->canAccessPanel($userId->value());

        $this->assertFalse($result);
    }

    public function test_it_returns_false_when_user_not_found_for_panel_access(): void
    {
        $userId = UserId::generate();

        $this->userModelQuery
            ->shouldReceive('findModelById')
            ->once()
            ->with(Mockery::on(fn ($arg) => $arg->value() === $userId->value()))
            ->andReturn(null);

        $result = $this->service->canAccessPanel($userId->value());

        $this->assertFalse($result);
    }

    public function test_it_anonymizes_user_data(): void
    {
        $userId = UserId::generate();
        $userModel = Mockery::mock(UserModel::class)->makePartial();
        $userModel->id = $userId->value();
        $userModel->email = 'Ana@Example.org';
        $userModel->email_verified_at = now();

        $this->userModelQuery
            ->shouldReceive('findModelByIdWithTrashed')
            ->once()
            ->with(Mockery::on(fn ($arg) => $arg->value() === $userId->value()))
            ->andReturn($userModel);

        $rolesRelation = Mockery::mock(BelongsToMany::class);
        $rolesRelation->shouldReceive('pluck')->once()->with('roles.name')->andReturn(collect(['member']));
        $rolesRelation->shouldReceive('detach')->once();
        $userModel->shouldReceive('roles')->twice()->andReturn($rolesRelation);
        // Every role taken away leaves an entry in the role history
        $this->audit->shouldReceive('roleRemoved')->once()->with($userModel, 'member');
        // Without its roles the user must lose access at once, not when the cache expires
        $this->authService->shouldReceive('invalidateCacheFor')->once()->with($userModel);
        // The personal calendar address goes too
        $this->calendarFeedTokens->shouldReceive('revoke')->once()->with($userId->value());
        // Everything else, the account row included, goes through every personal data source (core#1055)
        $subjects = [];
        $this->personalData->shouldReceive('eraseFor')->once()->andReturnUsing(function (PersonalDataSubject $subject) use (&$subjects): PersonalDataErasuresResultDTO {
            $subjects[] = $subject;

            return PersonalDataErasuresResultDTO::read([]);
        });

        $this->service->anonymize($userId->value());

        $this->assertCount(1, $subjects);
        $this->assertSame(strtolower($userId->value()), $subjects[0]->userId());
        $this->assertSame('ana@example.org', $subjects[0]->email(), 'A verified address is part of the account.');
    }

    public function test_an_unverified_address_is_not_part_of_the_account(): void
    {
        $userId = UserId::generate();
        $userModel = $this->anonymizableUser($userId);
        $userModel->email = 'somebody-else@example.org';
        $userModel->email_verified_at = null;

        $asked = null;
        $this->personalData->shouldReceive('eraseFor')->once()->andReturnUsing(static function (PersonalDataSubject $subject) use (&$asked): PersonalDataErasuresResultDTO {
            $asked = $subject;

            return PersonalDataErasuresResultDTO::read([]);
        });

        $result = $this->service->anonymize($userId->value());

        $this->assertInstanceOf(PersonalDataSubject::class, $asked);
        $this->assertNull($asked->email(), 'An address nobody confirmed may be somebody else\'s.');
        $this->assertTrue($result->isComplete(), 'Left out on purpose, not unreadable.');
    }

    public function test_an_unreadable_stored_address_never_stops_the_anonymization(): void
    {
        $userId = UserId::generate();
        $userModel = $this->anonymizableUser($userId);
        $userModel->email = "broken\naddress";

        $asked = null;
        $this->personalData->shouldReceive('eraseFor')->once()->andReturnUsing(static function (PersonalDataSubject $subject) use (&$asked): PersonalDataErasuresResultDTO {
            $asked = $subject;

            return PersonalDataErasuresResultDTO::read([]);
        });

        $result = $this->service->anonymize($userId->value());

        $this->assertInstanceOf(PersonalDataSubject::class, $asked);
        $this->assertNull($asked->email(), 'The account is erased by its id alone.');
        $this->assertTrue($result->addressUnreadable, 'Whoever asked is told.');
        $this->assertFalse($result->isComplete());
    }

    public function test_nothing_is_anonymized_when_a_source_fails(): void
    {
        $userId = UserId::generate();
        $this->anonymizableUser($userId);

        $this->personalData->shouldReceive('eraseFor')->once()->andReturn(PersonalDataErasuresResultDTO::failed(['forum.posts']));
        $this->authService->shouldNotReceive('invalidateCacheFor');

        try {
            $this->service->anonymize($userId->value());
            $this->fail('A failed erasure must stop the anonymization.');
        } catch (PersonalDataErasureFailedException $exception) {
            $this->assertSame(['forum.posts'], $exception->failedSources);
        }
    }

    public function test_content_transfer_also_erases_every_source(): void
    {
        $userId = UserId::generate();
        $this->anonymizableUser($userId);

        $erased = 0;
        $this->personalData->shouldReceive('eraseFor')->once()->andReturnUsing(static function () use (&$erased): PersonalDataErasuresResultDTO {
            $erased++;

            return PersonalDataErasuresResultDTO::read([]);
        });
        $this->authService->shouldReceive('invalidateCacheFor')->once();

        $this->service->anonymizeWithContentTransfer(new AnonymizeUserDTO(userId: $userId->value(), contentAction: 'anonymize'));

        $this->assertSame(1, $erased);
    }

    private function anonymizableUser(UserId $userId): UserModel&MockInterface
    {
        $userModel = Mockery::mock(UserModel::class)->makePartial();
        $userModel->id = $userId->value();
        $userModel->email = 'ana@example.org';
        $userModel->email_verified_at = now();

        $this->userModelQuery->shouldReceive('findModelByIdWithTrashed')->andReturn($userModel);
        $rolesRelation = Mockery::mock(BelongsToMany::class);
        $rolesRelation->shouldReceive('pluck')->andReturn(collect([]));
        $rolesRelation->shouldReceive('detach');
        $userModel->shouldReceive('roles')->andReturn($rolesRelation);
        $this->authService->shouldReceive('invalidateCacheFor')->byDefault();
        $this->calendarFeedTokens->shouldReceive('revoke');

        return $userModel;
    }

    public function test_it_throws_exception_when_anonymizing_nonexistent_user(): void
    {
        $userId = UserId::generate();

        $this->userModelQuery
            ->shouldReceive('findModelByIdWithTrashed')
            ->once()
            ->with(Mockery::on(fn ($arg) => $arg->value() === $userId->value()))
            ->andReturn(null);

        $this->expectException(UserNotFoundException::class);

        $this->service->anonymize($userId->value());
    }

    public function test_is_admin_returns_true_for_admin_role(): void
    {
        $userId = UserId::generate();
        $userModel = Mockery::mock(UserModel::class);

        $this->userModelQuery
            ->shouldReceive('findModelById')
            ->once()
            ->with(Mockery::on(fn ($arg) => $arg->value() === $userId->value()))
            ->andReturn($userModel);

        $this->authService
            ->shouldReceive('hasRole')
            ->once()
            ->with($userModel, 'admin')
            ->andReturn(true);

        $result = $this->service->isAdmin($userId->value());

        $this->assertTrue($result);
    }

    public function test_is_admin_returns_false_for_non_admin_role(): void
    {
        $userId = UserId::generate();
        $userModel = Mockery::mock(UserModel::class);

        $this->userModelQuery
            ->shouldReceive('findModelById')
            ->once()
            ->with(Mockery::on(fn ($arg) => $arg->value() === $userId->value()))
            ->andReturn($userModel);

        $this->authService
            ->shouldReceive('hasRole')
            ->once()
            ->with($userModel, 'admin')
            ->andReturn(false);

        $result = $this->service->isAdmin($userId->value());

        $this->assertFalse($result);
    }

    public function test_is_admin_returns_false_when_user_not_found(): void
    {
        $userId = UserId::generate();

        $this->userModelQuery
            ->shouldReceive('findModelById')
            ->once()
            ->with(Mockery::on(fn ($arg) => $arg->value() === $userId->value()))
            ->andReturn(null);

        $result = $this->service->isAdmin($userId->value());

        $this->assertFalse($result);
    }

    public function test_anonymize_with_content_transfer_throws_exception_when_user_not_found(): void
    {
        $userId = UserId::generate();

        $dto = new AnonymizeUserDTO(
            userId: $userId->value(),
            contentAction: 'anonymize',
        );

        $this->userModelQuery
            ->shouldReceive('findModelByIdWithTrashed')
            ->once()
            ->with(Mockery::on(fn ($arg) => $arg->value() === $userId->value()))
            ->andReturn(null);

        $this->expectException(UserNotFoundException::class);

        $this->service->anonymizeWithContentTransfer($dto);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}
