<?php

declare(strict_types=1);

namespace App\Application\Messaging\DTOs;

/**
 * A person as messaging shows them: public name and avatar, and their profile address only when the
 * viewer may see that profile. Never the account id, account name or email.
 */
final readonly class PersonDTO
{
    public function __construct(
        public string $name,
        public ?string $avatarUrl,
        /** Profile address; null when the viewer may not see that profile */
        public ?string $handle,
        /** An anonymized account: shown as «Una cuenta eliminada» */
        public bool $erased = false,
    ) {}

    /**
     * @return array{name: string, avatarUrl: string|null, handle: string|null, profileUrl: string|null, erased: bool}
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'avatarUrl' => $this->avatarUrl,
            'handle' => $this->handle,
            'profileUrl' => $this->handle === null ? null : '/miembros/'.$this->handle,
            'erased' => $this->erased,
        ];
    }
}
