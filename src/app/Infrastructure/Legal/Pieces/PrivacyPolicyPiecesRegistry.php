<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Pieces;

use App\Application\Legal\Services\PrivacyPolicyPiecesRegistryInterface;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Container\Container;

final class PrivacyPolicyPiecesRegistry implements PrivacyPolicyPiecesRegistryInterface
{
    /** @var array<class-string, string> */
    private array $classes = [];

    /** @var array<string, string> */
    private array $unreadable = [];

    /** @var array<string, true> */
    private array $undeclared = [];

    private readonly DailyWarnings $warnings;

    public function __construct(private readonly Container $container, ?Cache $cache = null)
    {
        $this->warnings = new DailyWarnings(
            PrivacyPolicyPiecesReader::WARNING_PREFIX,
            fn (): Cache => $cache ?? $this->container->make(Cache::class),
        );
    }

    public function register(string $class, string $module): void
    {
        if (isset($this->classes[$class]) && $this->classes[$class] !== $module) {
            // Two owners for one class: neither can be told apart, so the second module is unreadable
            $this->warnings->warn('registry|'.$class.'|owner_conflict', 'A privacy policy pieces class is registered by two modules.', ['class' => $class, 'module' => $module, 'owner' => $this->classes[$class]]);
            $this->markUnreadable($module, 'owner_conflict');

            return;
        }

        $this->classes[$class] = $module;
    }

    public function registerMany(array $classes, string $module): void
    {
        foreach ($classes as $class) {
            $this->register($class, $module);
        }
    }

    public function markUnreadable(string $module, string $reason = 'hook'): void
    {
        $this->unreadable[$module] = $reason;
    }

    public function markUndeclared(string $module): void
    {
        $this->undeclared[$module] = true;
    }

    public function unregisterModule(string $module): void
    {
        $this->classes = array_filter($this->classes, static fn (string $owner): bool => $owner !== $module);
        unset($this->unreadable[$module], $this->undeclared[$module]);
    }

    public function classes(): array
    {
        return $this->classes;
    }

    public function markedUnreadable(): array
    {
        return $this->unreadable;
    }

    public function undeclared(): array
    {
        $modules = array_keys($this->undeclared);
        sort($modules);

        return $modules;
    }
}
