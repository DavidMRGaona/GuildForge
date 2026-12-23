<?php

declare(strict_types=1);

namespace App\Infrastructure\AnnouncedContent;

use App\Application\AnnouncedContent\DTOs\AnnouncedContentSourceRegistrationDTO;
use App\Application\AnnouncedContent\Services\AnnouncedContentSourceRegistryInterface;

final class AnnouncedContentSourceRegistry implements AnnouncedContentSourceRegistryInterface
{
    /**
     * By class and owner: a class two owners register stays twice, so the reader refuses the one
     * whose type is not its owner's instead of the last one silently winning.
     *
     * @var array<string, AnnouncedContentSourceRegistrationDTO>
     */
    private array $sources = [];

    /** @var array<string, true> */
    private array $unreadable = [];

    public function register(string $class, ?string $module = null): void
    {
        $this->sources[$class.'|'.$module] = new AnnouncedContentSourceRegistrationDTO($class, $module);
        ksort($this->sources, SORT_STRING);
    }

    public function registerMany(array $classes, ?string $module = null): void
    {
        foreach ($classes as $class) {
            $this->register($class, $module);
        }
    }

    public function markUnreadable(string $module): void
    {
        $this->unreadable[$module] = true;
    }

    public function isUnreadable(string $module): bool
    {
        return isset($this->unreadable[$module]);
    }

    public function ofOwner(string $owner): array
    {
        return array_values(array_filter(
            $this->sources,
            static fn (AnnouncedContentSourceRegistrationDTO $registration): bool => $registration->owner() === $owner,
        ));
    }
}
