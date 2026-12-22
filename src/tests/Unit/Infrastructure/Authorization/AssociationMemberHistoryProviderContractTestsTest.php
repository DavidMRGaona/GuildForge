<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Authorization;

use App\Application\Authorization\Contracts\AssociationMemberHistoryProviderInterface;
use App\Domain\Authorization\ValueObjects\MembershipDay;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\Support\Authorization\AssociationMemberHistoryProviderContractTests;
use Tests\Support\Authorization\FakeAssociationMemberCountProvider;
use Tests\Support\Authorization\FakeAssociationMemberHistoryProvider;
use Tests\Support\Authorization\FakeRegisterMember;
use Tests\Support\Authorization\FakesAssociationMemberCountProvider;
use Tests\Support\Authorization\FakesAssociationMemberHistoryProvider;
use Tests\TestCase;

/**
 * The contract tests modules run, run here against the fake, so they are known to pass for a
 * provider that keeps the contract.
 */
final class AssociationMemberHistoryProviderContractTestsTest extends TestCase
{
    use AssociationMemberHistoryProviderContractTests;
    use FakesAssociationMemberCountProvider;
    use FakesAssociationMemberHistoryProvider;
    use LazilyRefreshDatabase;

    private FakeAssociationMemberHistoryProvider $provider;

    private FakeAssociationMemberCountProvider $count;

    protected function setUp(): void
    {
        parent::setUp();

        $this->provider = $this->fakeAssociationMemberHistoryProvider('example-module');
        $this->provider->approximate = true;
        $this->count = $this->fakeAssociationMemberCountProvider(module: 'example-module');
    }

    protected function associationMemberHistoryProvider(): AssociationMemberHistoryProviderInterface
    {
        return $this->app->make(FakeAssociationMemberHistoryProvider::class);
    }

    protected function associationMemberHistoryProviderOwner(): string
    {
        return 'example-module';
    }

    protected function createRegisterMember(MembershipDay $firstDay, ?MembershipDay $lastDay, bool $withAccount, ?MembershipDay $bornOn): ?string
    {
        $accountId = $withAccount ? UserModel::factory()->create()->id : null;
        $this->provider->members[] = new FakeRegisterMember($firstDay, $lastDay, $accountId, $bornOn);

        if (! $lastDay instanceof MembershipDay) {
            $this->count->count++;
        }

        return $accountId;
    }
}
