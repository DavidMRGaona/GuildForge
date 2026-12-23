<?php

declare(strict_types=1);

namespace App\Application\DTOs\Response;

/**
 * Who signs something public. Never the account name, which visitors must not see (core#1164).
 */
final readonly class AuthorResponseDTO
{
    /**
     * @param  string|null  $displayName  the public name; null without one, and the site signs then
     */
    public function __construct(
        public string $id,
        public ?string $displayName,
        public ?string $avatarPublicId,
    ) {}
}
