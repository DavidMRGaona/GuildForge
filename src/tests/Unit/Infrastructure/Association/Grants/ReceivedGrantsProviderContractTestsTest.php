<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Association\Grants;

use App\Application\Association\Grants\Contracts\ReceivedGrantsProviderInterface;
use App\Application\Association\Grants\DTOs\ReceivedGrantDTO;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\AssertionFailedError;
use RuntimeException;
use Tests\Support\Association\Grants\FakeReceivedGrantsProvider;
use Tests\Support\Association\Grants\FakesReceivedGrants;
use Tests\Support\Association\Grants\ReceivedGrantsProviderContractTests;
use Tests\TestCase;

/**
 * The contract tests modules run, run here against the fake, so they are known to pass for a
 * provider that keeps the contract and to fail for one that does not.
 */
final class ReceivedGrantsProviderContractTestsTest extends TestCase
{
    use FakesReceivedGrants;
    use LazilyRefreshDatabase;
    use ReceivedGrantsProviderContractTests;

    private FakeReceivedGrantsProvider $provider;

    /** @var list<string> Awarded, and not offered */
    private array $forgotten = [];

    private bool $offersRejected = false;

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

    protected function createAwardedGrants(): array
    {
        $ids = ['grant-in-force', 'grant-justified', 'grant-closed'];
        foreach (array_diff($ids, $this->forgotten) as $id) {
            $this->provider->grants[] = $this->grant($id);
        }

        return $ids;
    }

    protected function createGrantsNotAwarded(): void
    {
        if ($this->offersRejected) {
            $this->provider->grants[] = $this->grant('grant-rejected');
        }
    }

    public function test_a_provider_that_forgets_the_ones_justified_fails(): void
    {
        $this->forgotten = ['grant-justified'];

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('also once justified or closed');

        $this->test_received_grants_are_read_by_the_core();
    }

    public function test_a_provider_that_offers_a_rejected_one_fails(): void
    {
        $this->offersRejected = true;

        $this->expectException(AssertionFailedError::class);

        $this->test_received_grants_leave_out_what_nobody_awarded();
    }

    public function test_a_provider_that_throws_when_there_are_none_fails(): void
    {
        $this->provider->failure = new RuntimeException('There are no grants');

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('The core could not read the grants');

        $this->test_received_grants_are_read_by_the_core();
    }

    private function grant(string $id): ReceivedGrantDTO
    {
        return new ReceivedGrantDTO($id, 'Ayuntamiento', 'Ayudas a asociaciones 2027', null, '2027-03-15', 300_000, 0, 0);
    }
}
