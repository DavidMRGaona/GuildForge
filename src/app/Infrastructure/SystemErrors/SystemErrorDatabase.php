<?php

declare(strict_types=1);

namespace App\Infrastructure\SystemErrors;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;

/**
 * The connection server errors are written through (core#955): a copy of the default one, opened
 * apart, so whatever the request's transaction holds (a rollback, the impersonation's safety net,
 * which never commits) does not decide whether the error is kept.
 *
 * Installations never configure it: it is copied from the default connection when first used, after
 * the parallel test runner has chosen its database. A configuration named so is used as it is (tests
 * point it at a database of their own). An in-memory SQLite database cannot be opened twice, so there
 * (tests only) the default connection itself is used.
 */
final class SystemErrorDatabase
{
    public const string CONNECTION = 'system_errors';

    private const string MEMORY = ':memory:';

    public function __construct(
        private readonly DatabaseManager $database,
        private readonly Config $config,
    ) {}

    public function connection(): Connection
    {
        $name = $this->name();
        $connection = $this->database->connection($name);
        assert($connection instanceof Connection);

        return $connection;
    }

    /** Whether the errors go through a connection apart from the request's */
    public function isOwn(): bool
    {
        return $this->name() === self::CONNECTION;
    }

    /**
     * Closes the connection apart after each write: errors are rare, and a worker or a test would
     * otherwise keep one more database session open for nothing.
     */
    public function release(): void
    {
        if ($this->isOwn()) {
            $this->database->purge(self::CONNECTION);
        }
    }

    private function name(): string
    {
        $key = 'database.connections.'.self::CONNECTION;
        if (is_array($this->config->get($key))) {
            return self::CONNECTION;
        }

        $default = (string) $this->config->get('database.default');
        $settings = $this->config->get('database.connections.'.$default);
        if (! is_array($settings)) {
            return $default;
        }

        if (($settings['driver'] ?? null) === 'sqlite' && ($settings['database'] ?? null) === self::MEMORY) {
            return $default;
        }

        $this->config->set($key, $settings);

        return self::CONNECTION;
    }
}
