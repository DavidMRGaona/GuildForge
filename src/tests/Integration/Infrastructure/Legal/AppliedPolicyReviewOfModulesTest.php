<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\Legal;

use App\Application\Legal\DTOs\PolicyAssemblyDTO;
use App\Application\Legal\DTOs\PolicyChangeDTO;
use App\Application\Legal\Services\AppliedPolicyReviewInterface;
use App\Application\Legal\Services\AssembledPolicyInterface;
use App\Application\Legal\Services\LegalTextStoreInterface;
use App\Application\Legal\Services\PolicyAssemblyRunnerInterface;
use App\Application\Legal\Services\PolicyPiecesKeeperInterface;
use App\Application\Legal\Services\PolicyPiecesKeepRunnerInterface;
use App\Domain\Modules\ValueObjects\ModuleName;
use App\Filament\Support\LegalPolicy\AssembledPolicyPanel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Legal\FakePolicyPiecesKeepRunner;
use Tests\Support\Legal\InProcessPolicyAssemblyRunner;
use Tests\Support\Legal\WritesPolicyModules;
use Tests\TestCase;

/**
 * What is told of the applied privacy policy as a real module comes, changes and goes (core#1287).
 */
final class AppliedPolicyReviewOfModulesTest extends TestCase
{
    use LazilyRefreshDatabase;
    use WritesPolicyModules;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->useModulesFolder();
        $this->app->instance(PolicyPiecesKeepRunnerInterface::class, new FakePolicyPiecesKeepRunner(function (string $module): bool {
            $this->startAgain();
            $this->app->make(PolicyPiecesKeeperInterface::class)->review($module);

            return true;
        }));
        $this->app->instance(PolicyAssemblyRunnerInterface::class, new InProcessPolicyAssemblyRunner(fn (): PolicyAssemblyDTO => $this->assembly()));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->modulesPath);
        parent::tearDown();
    }

    /**
     * @return list<string>
     */
    private function told(): array
    {
        Cache::forget('legal_policy_assembly:last');
        $review = $this->app->make(AppliedPolicyReviewInterface::class);
        $review->check();

        return array_map(static fn (PolicyChangeDTO $change): string => $change->kind->value.' '.$change->module, $review->status()->changes);
    }

    private function applyWhatComesOut(): void
    {
        Cache::forget('legal_policy_assembly:last');
        $state = $this->app->make(LegalTextStoreInterface::class)->privacyPolicy()->fingerprint();
        $this->assertNull($this->app->make(AssembledPolicyInterface::class)->apply($this->assembly()->fingerprint(), $state, true, null)->reason);
    }

    private function release(string $version, string $text): void
    {
        $this->writeModule($version, $text);
        $this->startAgain();
        $this->manager()->discover();
    }

    public function test_only_a_change_of_what_the_module_says_is_told(): void
    {
        $book = ModuleName::fromString('book-club');
        $this->applyWhatComesOut();
        $this->release('1.0.0', 'Las lecturas que apunta.');
        $this->assertSame([], $this->told(), 'On the site and never turned on, it has no data');

        $this->manager()->enable($book);
        $this->assertSame(['module_added book-club'], $this->told());
        $this->applyWhatComesOut();
        $this->assertSame([], $this->told());

        $this->manager()->disable($book);
        $this->assertSame([], $this->told(), 'Turned off, its copy says the same');
        $this->manager()->enable($book);
        $this->assertSame([], $this->told());

        $this->release('1.1.0', 'Las lecturas que apunta.');
        $this->assertSame([], $this->told(), 'Another version with the same text');

        $this->release('1.2.0', 'Las lecturas y las reseñas que escribe.');
        $this->assertSame(['module_changed book-club'], $this->told());
        $this->applyWhatComesOut();

        $this->manager()->uninstall($book);
        $this->assertSame([], $this->told(), 'Its data is still there, and so is its text');
    }

    public function test_a_module_deleted_with_its_data_is_told_by_the_name_it_had(): void
    {
        $book = ModuleName::fromString('book-club');
        $this->release('1.0.0', 'Las lecturas que apunta.');
        $this->manager()->enable($book);
        $this->applyWhatComesOut();

        $this->manager()->uninstall($book, deleteData: true);

        $this->assertSame(['module_removed book-club'], $this->told());
        $this->assertSame('Club de lectura', $this->app->make(AssembledPolicyPanel::class)->review()['changes'][0]['module']);
    }
}
