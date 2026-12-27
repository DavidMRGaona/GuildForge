<?php

declare(strict_types=1);

namespace App\Infrastructure\Modules\Services;

use App\Application\Modules\DTOs\ModuleRemovalWarningsDTO;
use App\Application\Modules\Services\ModuleRemovalWarningsInterface;
use App\Domain\Modules\Entities\Module;
use App\Domain\Modules\Enums\ModuleRemoval;
use App\Modules\ModuleLoader;
use App\Modules\ModuleServiceProvider;
use Illuminate\Database\ConnectionInterface;
use Psr\Log\LoggerInterface;
use Throwable;

final readonly class ModuleRemovalWarnings implements ModuleRemovalWarningsInterface
{
    public function __construct(
        private ModuleLoader $loader,
        private ConnectionInterface $database,
        private LoggerInterface $logger,
    ) {}

    public function of(Module $module, ModuleRemoval $removal): ModuleRemovalWarningsDTO
    {
        // Discovered, never turned on: nothing of it ever ran
        if (! $module->isInstalled() && ! $module->isEnabled()) {
            return ModuleRemovalWarningsDTO::of([]);
        }

        try {
            $provider = $this->loader->providerOf($module);

            if (! $provider instanceof ModuleServiceProvider) {
                return $this->unchecked($module, 'no_provider');
            }

            // In a transaction of its own, so a query that fails breaks nothing of whoever asks
            /** @var array<mixed> $answer a module's answer, checked rather than trusted */
            $answer = $this->database->transaction(static fn (): array => $provider->warningsBeforeRemoval($removal));
            $texts = array_filter($answer, is_string(...));

            return count($texts) === count($answer)
                ? ModuleRemovalWarningsDTO::of($texts)
                : $this->unchecked($module, 'not_texts');
        } catch (Throwable $exception) {
            return $this->unchecked($module, $exception::class);
        }
    }

    private function unchecked(Module $module, string $reason): ModuleRemovalWarningsDTO
    {
        $this->logger->warning('A module could not say what it leaves pending', [
            'module' => $module->name()->value,
            'reason' => $reason,
        ]);

        return ModuleRemovalWarningsDTO::unchecked();
    }
}
