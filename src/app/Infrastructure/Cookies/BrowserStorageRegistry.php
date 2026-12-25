<?php

declare(strict_types=1);

namespace App\Infrastructure\Cookies;

use App\Application\Cookies\DTOs\DeclaredBrowserStorageDTO;
use App\Application\Cookies\Services\BrowserStorageRegistryInterface;

final class BrowserStorageRegistry implements BrowserStorageRegistryInterface
{
    /** @var array<string, array<string, DeclaredBrowserStorageDTO>> */
    private array $byModule = [];

    public function declare(string $module, DeclaredBrowserStorageDTO $storage): void
    {
        $this->byModule[$module][$storage->name] = $storage;
    }

    public function of(string $module): array
    {
        return array_values($this->byModule[$module] ?? []);
    }
}
