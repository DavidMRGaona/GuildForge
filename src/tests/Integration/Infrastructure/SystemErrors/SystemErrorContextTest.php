<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\SystemErrors;

use App\Infrastructure\SystemErrors\SystemErrorContext;
use Tests\TestCase;

/**
 * Where an error happens (core#955): the job running, else the route, else the command `artisan` was
 * started with, by name only.
 */
final class SystemErrorContextTest extends TestCase
{
    /** @var array<mixed>|null */
    private ?array $argv = null;

    protected function setUp(): void
    {
        parent::setUp();

        $argv = $_SERVER['argv'] ?? null;
        $this->argv = is_array($argv) ? $argv : null;
    }

    protected function tearDown(): void
    {
        $_SERVER['argv'] = $this->argv;

        parent::tearDown();
    }

    public function test_the_command_is_the_one_artisan_was_started_with_without_its_arguments(): void
    {
        $_SERVER['argv'] = ['artisan', '--env=production', 'system-errors:notify', 'secret@example.com'];

        $this->assertSame([SystemErrorContext::COMMAND, 'system-errors:notify'], $this->context()->current());
    }

    public function test_a_web_request_never_takes_its_query_string_for_a_command(): void
    {
        // With register_argc_argv, PHP-FPM fills argv from the query string (`/?artisan+anything`)
        $_SERVER['argv'] = ['artisan', 'anything'];

        $this->assertNull((new SystemErrorContext($this->app->make('router'), 'fpm-fcgi'))->current());
    }

    public function test_outside_artisan_there_is_no_command(): void
    {
        $_SERVER['argv'] = ['vendor/bin/phpunit', 'tests/Feature/Example.php'];

        $this->assertNull($this->context()->current());
    }

    public function test_a_running_job_comes_first_and_leaves_when_it_ends(): void
    {
        $_SERVER['argv'] = ['artisan', 'queue:work'];
        $context = $this->context();

        $context->jobStarted('App\\Jobs\\Example');
        $this->assertSame([SystemErrorContext::JOB, 'App\\Jobs\\Example'], $context->current());

        $context->jobEnded();
        $this->assertSame([SystemErrorContext::COMMAND, 'queue:work'], $context->current());
    }

    private function context(): SystemErrorContext
    {
        return new SystemErrorContext($this->app->make('router'), 'cli');
    }
}
