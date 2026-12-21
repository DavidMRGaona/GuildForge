<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Authorization;

use App\Application\Authorization\Contracts\AssociationMemberCountProviderInterface;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\Support\Authorization\AssociationMemberCountProviderContractTests;
use Tests\Support\Authorization\FakeAssociationMemberCountProvider;
use Tests\Support\Authorization\FakesAssociationMemberCountProvider;
use Tests\TestCase;

/**
 * The contract tests modules run, run here against the fake, so they are known to pass for a
 * provider that keeps the contract.
 */
final class AssociationMemberCountProviderContractTestsTest extends TestCase
{
    use AssociationMemberCountProviderContractTests;
    use FakesAssociationMemberCountProvider;
    use LazilyRefreshDatabase;

    private FakeAssociationMemberCountProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->provider = $this->fakeAssociationMemberCountProvider(module: 'example-module');
    }

    protected function associationMemberCountProvider(): AssociationMemberCountProviderInterface
    {
        return $this->app->make(FakeAssociationMemberCountProvider::class);
    }

    protected function associationMemberCountProviderOwner(): string
    {
        return 'example-module';
    }

    protected function createCurrentMember(bool $withAccount): void
    {
        $this->provider->count++;
    }

    protected function createFormerMember(): void
    {
        // The fake counts only what it was given: a former member is simply not there
    }
}
