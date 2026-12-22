<?php

declare(strict_types=1);

namespace Tests\Integration\Config;

use Laravel\Scout\EngineManager;
use Laravel\Scout\Engines\MeilisearchEngine;
use Laravel\Scout\Engines\NullEngine;
use Tests\TestCase;

/**
 * A module runs its tests with its own phpunit.xml, which may say nothing about Scout, so the
 * environment of whoever runs them (its .env included) could name a real search engine (#1102).
 */
final class TestSearchEngineTest extends TestCase
{
    private const string VARIABLE = 'SCOUT_DRIVER';

    protected function tearDown(): void
    {
        $this->setEnvironment('null');

        parent::tearDown();
    }

    public function test_the_application_starts_without_a_search_engine_whatever_the_environment_says(): void
    {
        $this->setEnvironment('meilisearch');

        $this->refreshApplication();

        $this->assertNull(config('scout.driver'));
        $this->assertInstanceOf(NullEngine::class, $this->app->make(EngineManager::class)->engine());
    }

    public function test_a_test_can_still_ask_for_a_search_engine(): void
    {
        // Nothing is sent: building the engine does not connect to the host
        config(['scout.driver' => 'meilisearch', 'scout.meilisearch.host' => 'http://127.0.0.1:1', 'scout.meilisearch.key' => 'none']);

        $this->assertInstanceOf(MeilisearchEngine::class, $this->app->make(EngineManager::class)->engine());
    }

    /** Where env() looks, in any of its three places. */
    private function setEnvironment(string $value): void
    {
        putenv(self::VARIABLE.'='.$value);
        $_ENV[self::VARIABLE] = $_SERVER[self::VARIABLE] = $value;
    }
}
