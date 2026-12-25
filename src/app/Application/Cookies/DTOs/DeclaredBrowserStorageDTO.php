<?php

declare(strict_types=1);

namespace App\Application\Cookies\DTOs;

use App\Domain\Cookies\Enums\BrowserStorageKind;

/**
 * Something kept in the visitor's browser that is not a cookie (core#1307), declared so the cookie policy
 * can list it. The name is the key as written, ending in `*` when it changes («my_module_draft_*»).
 */
final readonly class DeclaredBrowserStorageDTO
{
    /**
     * @param  string|null  $duration  only when it is not what the kind of storage says by itself
     */
    public function __construct(
        public string $name,
        public string $purpose,
        public BrowserStorageKind $kind,
        public ?string $duration = null,
    ) {}
}
