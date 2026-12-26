<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Association\Grants;

use App\Application\Association\Grants\Contracts\ReceivedGrantsProviderInterface;
use App\Application\Association\Grants\DTOs\ReceivedGrantDTO;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\Support\Association\Grants\FakeReceivedGrantsProvider;
use Tests\Support\Association\Grants\FakesReceivedGrants;
use Tests\Support\Association\Grants\ReceivedGrantsProviderContractTests;
use Tests\TestCase;

/**
 * The contract tests modules run, run here against the fake, so they are known to pass for a
 * provider that keeps the contract.
 */
final class ReceivedGrantsProviderContractTestsTest extends TestCase
{
    use FakesReceivedGrants;
    use LazilyRefreshDatabase;
    use ReceivedGrantsProviderContractTests;

    private FakeReceivedGrantsProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->provider = $this->fakeReceivedGrants(module: 'example-module');
    }

    protected function receivedGrantsProvider(): ReceivedGrantsProviderInterface
    {
        return $this->app->make(FakeReceivedGrantsProvider::class);
    }

    protected function receivedGrantsProviderOwner(): string
    {
        return 'example-module';
    }

    protected function createAwardedGrant(): string
    {
        $id = 'grant-'.(count($this->provider->grants) + 1);
        $this->provider->grants[] = new ReceivedGrantDTO($id, 'Ayuntamiento', 'Ayudas a asociaciones 2027', null, '2027-03-15', 300_000, 0, 0);

        return $id;
    }

    protected function createGrantsNotAwarded(): void
    {
        // The fake offers only what it was given: a grant nobody awarded is simply not there
    }
}
