<?php

declare(strict_types=1);

namespace App\Application\Messaging\DTOs;

/**
 * Somebody the person blocked, as their own list shows them. The key unblocks them without naming
 * the account: it is opaque, never an account id.
 */
final readonly class BlockedPersonDTO
{
    public function __construct(
        public string $name,
        public ?string $avatarUrl,
        public string $key,
    ) {}

    /**
     * @return array{name: string, avatarUrl: string|null, key: string}
     */
    public function toArray(): array
    {
        return ['name' => $this->name, 'avatarUrl' => $this->avatarUrl, 'key' => $this->key];
    }
}
