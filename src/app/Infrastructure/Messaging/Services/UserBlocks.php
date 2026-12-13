<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Services;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Messaging\Services\UserBlocksInterface;
use DateTimeImmutable;

/**
 * UserBlocksInterface for modules: the core's blocks, out of reach while impersonating.
 */
final readonly class UserBlocks implements UserBlocksInterface
{
    public function __construct(
        private MessagingBlocks $blocks,
        private ImpersonationContextInterface $impersonation,
    ) {}

    public function block(string $blockerId, string $blockedId, ?DateTimeImmutable $at = null): void
    {
        if (! $this->impersonation->isActive()) {
            $this->blocks->block($blockerId, $blockedId, $at);
        }
    }

    public function unblock(string $blockerId, string $blockedId): void
    {
        if (! $this->impersonation->isActive()) {
            $this->blocks->unblock($blockerId, $blockedId);
        }
    }

    public function blockedBy(string $blockerId): array
    {
        return $this->impersonation->isActive() ? [] : $this->blocks->blockedBy($blockerId);
    }

    public function blockedAmong(string $viewerId, array $ids): array
    {
        return $this->impersonation->isActive() ? [] : $this->blocks->blockedAmong($viewerId, $ids);
    }

    public function blockersOf(string $blockedId, array $among): array
    {
        return $this->impersonation->isActive() ? [] : $this->blocks->blockersOf($blockedId, $among);
    }

    public function allBlockersOf(string $blockedId): array
    {
        return $this->impersonation->isActive() ? [] : $this->blocks->allBlockersOf($blockedId);
    }

    public function forget(string $accountId): void
    {
        // Anonymizing runs in its own transaction, never as an impersonated request's write
        $this->blocks->forget($accountId);
    }
}
