<?php

declare(strict_types=1);

namespace Tests;

use App\Application\Authorization\Services\PermissionSyncRunnerInterface;
use App\Application\Legal\Services\PolicyAssemblyRunnerInterface;
use App\Application\Legal\Services\PolicyPiecesKeepRunnerInterface;
use App\Application\Media\Services\MediaCatalogInterface;
use App\Application\Media\Services\MediaOriginalsInterface;
use App\Application\PrivateFiles\Services\PrivateFileStoreInterface;
use App\Application\Search\Services\SearchSyncRunnerInterface;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Testing\PendingCommand;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use LogicException;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\AssertionFailedError;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Authorization\FakePermissionSyncRunner;
use Tests\Support\Legal\FakePolicyPiecesKeepRunner;
use Tests\Support\Legal\InProcessPolicyAssemblyRunner;
use Tests\Support\Media\InMemoryMediaCatalog;
use Tests\Support\Media\InMemoryMediaOriginals;
use Tests\Support\PrivateFiles\InMemoryPrivateFileStore;
use Tests\Support\Search\FakeSearchSyncRunner;

abstract class TestCase extends BaseTestCase
{
    /**
     * No search engine in tests unless one sets `scout.driver` itself. Set here and not in a
     * phpunit.xml or bootstrap file because this class is all the modules share, and before the
     * application boots because migrations and seeders can already index (#1102). A variable already
     * set wins over the .env file.
     */
    public function createApplication(): Application
    {
        putenv('SCOUT_DRIVER=null');
        $_ENV['SCOUT_DRIVER'] = $_SERVER['SCOUT_DRIVER'] = 'null';

        return parent::createApplication();
    }

    /**
     * artisan() for a test that inspects the command (output, questions, exit code). artisan()
     * itself returns the exit code instead when console output mocking is off, as the framework
     * does internally (RefreshDatabase), so it cannot be narrowed.
     *
     * @param  array<string, mixed>  $parameters
     */
    protected function artisanCommand(string $command, array $parameters = []): PendingCommand
    {
        $pending = $this->artisan($command, $parameters);

        if (! $pending instanceof PendingCommand) {
            throw new LogicException('artisanCommand() needs console output mocking, which this test turned off.');
        }

        return $pending;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        // Livewire keeps "a component was rendered" and pending @assets in static properties
        // that only Livewire::test() resets, so a test that requested a panel page made the
        // next HTML response in the same process carry Livewire's injected <style> and scripts
        $this->app->make('livewire')->flushState();

        $this->app->instance(PermissionSyncRunnerInterface::class, new FakePermissionSyncRunner);
        $this->app->instance(SearchSyncRunnerInterface::class, new FakeSearchSyncRunner);
        $this->app->instance(PolicyPiecesKeepRunnerInterface::class, new FakePolicyPiecesKeepRunner);
        $this->app->instance(PolicyAssemblyRunnerInterface::class, new InProcessPolicyAssemblyRunner);
        $mediaCatalog = new InMemoryMediaCatalog;
        $this->app->instance(MediaCatalogInterface::class, $mediaCatalog);
        $this->app->instance(MediaOriginalsInterface::class, new InMemoryMediaOriginals($mediaCatalog));
        // The private file store calls Cloudinary too (core#1015)
        $this->app->instance(PrivateFileStoreInterface::class, new InMemoryPrivateFileStore);

        // Override Inertia's assertInertia macro to preserve float types in JSON round-trip.
        // Inertia 3 omits encryptHistory and clearHistory when they are false.
        TestResponse::macro('assertInertia', function (?\Closure $callback = null) {
            try {
                /** @var TestResponse<Response> $this */
                $this->assertViewHas('page');
                $pageData = $this->viewData('page');

                // Use JSON_PRESERVE_ZERO_FRACTION to maintain float types
                $page = json_decode(
                    json_encode($pageData, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR),
                    true
                );

                Assert::assertIsArray($page);
                Assert::assertArrayHasKey('component', $page);
                Assert::assertArrayHasKey('props', $page);
                Assert::assertArrayHasKey('url', $page);
                Assert::assertArrayHasKey('version', $page);
            } catch (AssertionFailedError) {
                Assert::fail('Not a valid Inertia response.');
            }

            $instance = AssertableInertia::fromArray($page['props']);

            // Use reflection to set private properties
            $reflection = new \ReflectionClass($instance);

            $componentProp = $reflection->getProperty('component');
            $componentProp->setValue($instance, $page['component']);

            $urlProp = $reflection->getProperty('url');
            $urlProp->setValue($instance, $page['url']);

            $versionProp = $reflection->getProperty('version');
            $versionProp->setValue($instance, $page['version']);

            $encryptHistoryProp = $reflection->getProperty('encryptHistory');
            $encryptHistoryProp->setValue($instance, $page['encryptHistory'] ?? false);

            $clearHistoryProp = $reflection->getProperty('clearHistory');
            $clearHistoryProp->setValue($instance, $page['clearHistory'] ?? false);

            if (isset($page['deferredProps'])) {
                $deferredPropsProp = $reflection->getProperty('deferredProps');
                $deferredPropsProp->setValue($instance, $page['deferredProps']);
            }

            if (isset($page['flash'])) {
                $flashProp = $reflection->getProperty('flash');
                $flashProp->setValue($instance, $page['flash']);
            }

            if ($callback instanceof \Closure) {
                $callback($instance);
            }

            return $this;
        });
    }
}
