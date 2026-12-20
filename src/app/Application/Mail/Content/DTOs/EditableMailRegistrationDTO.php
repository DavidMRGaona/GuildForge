<?php

declare(strict_types=1);

namespace App\Application\Mail\Content\DTOs;

/**
 * An editable mail the registry offers (core#1005): its key, its owner (null for the core) and its
 * class. Never an instance: whoever needs one builds it in its own request or job.
 */
final readonly class EditableMailRegistrationDTO
{
    public function __construct(
        public string $key,
        public ?string $module,
        public string $class,
    ) {}
}
