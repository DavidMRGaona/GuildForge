<?php

declare(strict_types=1);

namespace App\Infrastructure\Modules\Services;

use App\Application\Modules\DTOs\ModuleRemovalWarningsDTO;
use App\Application\Modules\Services\ModuleRemovalWarningsInterface;
use App\Domain\Modules\Entities\Module;
use App\Domain\Modules\Enums\ModuleRemoval;
use App\Domain\Modules\Exceptions\ModuleNotFoundException;
use App\Modules\ModuleLoader;
use App\Modules\ModuleServiceProvider;
use Illuminate\Database\Connection;
use Psr\Log\LoggerInterface;
use Throwable;

final readonly class ModuleRemovalWarnings implements ModuleRemovalWarningsInterface
{
    /** On PostgreSQL a module that waits for a row somebody holds, or asks too much, gives up: it is only a question */
    private const string LOCK_TIMEOUT = '2s';

    private const string STATEMENT_TIMEOUT = '5s';

    public function __construct(
        private ModuleLoader $loader,
        private ModuleMigrationRunner $migrations,
        private Connection $database,
        private LoggerInterface $logger,
    ) {}

    public function of(Module $module, ModuleRemoval $removal): ModuleRemovalWarningsDTO
    {
        try {
            if ($this->neverRan($module)) {
                return ModuleRemovalWarningsDTO::of([]);
            }

            $provider = $this->loader->providerOf($module);

            if (! $provider instanceof ModuleServiceProvider) {
                return $this->unchecked($module, 'no_provider');
            }

            $warnings = ModuleRemovalWarningsDTO::of($this->ask($provider, $removal));

            return $warnings->checked ? $warnings : $this->unchecked($module, 'unreadable_texts', $warnings);
        } catch (Throwable $exception) {
            return $this->unchecked($module, $exception::class);
        }
    }

    /**
     * Discovered and never turned on, with nothing left of an earlier installation: one uninstalled keeping
     * its data and put back only to delete it looks the same, except for its migrations.
     */
    private function neverRan(Module $module): bool
    {
        if ($module->isInstalled() || $module->isEnabled()) {
            return false;
        }

        try {
            return ! $this->migrations->hasRun($module);
        } catch (ModuleNotFoundException) {
            return true; // Without its files nothing of it can be deleted either
        }
    }

    /**
     * In a transaction always undone: a query that fails breaks nothing of whoever asks, nothing the module
     * writes stays, and the limits end with the question even inside another transaction.
     *
     * @return array<mixed>
     */
    private function ask(ModuleServiceProvider $provider, ModuleRemoval $removal): array
    {
        $level = $this->database->transactionLevel();
        $this->database->beginTransaction();

        try {
            if ($this->database->getDriverName() === 'pgsql') {
                $this->database->statement("SET LOCAL lock_timeout = '".self::LOCK_TIMEOUT."'");
                $this->database->statement("SET LOCAL statement_timeout = '".self::STATEMENT_TIMEOUT."'");
            }

            return $provider->warningsBeforeRemoval($removal);
        } finally {
            $this->database->rollBack($level);
        }
    }

    private function unchecked(Module $module, string $reason, ?ModuleRemovalWarningsDTO $warnings = null): ModuleRemovalWarningsDTO
    {
        $this->logger->warning('A module could not say what it leaves pending', [
            'module' => $module->name()->value,
            'reason' => $reason,
        ]);

        return $warnings ?? ModuleRemovalWarningsDTO::unchecked();
    }
}
