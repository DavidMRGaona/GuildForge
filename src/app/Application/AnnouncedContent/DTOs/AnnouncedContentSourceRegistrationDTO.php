<?php

declare(strict_types=1);

namespace App\Application\AnnouncedContent\DTOs;

use App\Domain\AnnouncedContent\ValueObjects\AnnouncedContentType;

/**
 * A registered announced content source (core#1169): the class (or container id) to build it from and
 * its owner, null for the core. Never an instance.
 */
final readonly class AnnouncedContentSourceRegistrationDTO
{
    public function __construct(
        public string $class,
        public ?string $module,
    ) {}

    /** The first part its type must have */
    public function owner(): string
    {
        return $this->module ?? AnnouncedContentType::CORE_OWNER;
    }
}
