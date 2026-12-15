<?php

declare(strict_types=1);

namespace App\Infrastructure\SystemErrors;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;

/**
 * The connection every read and write of `system_errors` goes through (core#955): a copy of the
 * default one, opened apart, so whatever the request's transaction holds (a rollback, the
 * impersonation's safety net, which never commits) does not decide whether the error is kept. The
 * model uses it too, so nothing waits on a row the request's own transaction keeps locked.
 *
 * Installations never configure it: it is copied from the default connection when first used, after
 * the parallel test runner has chosen its database. A configuration named so is used as it is (tests
 * point it at a database of their own). An in-memory SQLite database cannot be opened twice, so there
 * (tests only) the default connection itself is used.
 */
final readonly class SystemErrorDatabase
{
    public const string CONNECTION = 'system_errors';

    private const string MEMORY = ':memory:';

    public function __construct(
        private DatabaseManager $database,
        private Config $config,
    ) {}

    public function connection(): Connection
    {
        return $this->database->connection($this->name());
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

    public function name(): string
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
