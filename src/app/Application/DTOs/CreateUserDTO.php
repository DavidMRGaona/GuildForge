<?php

declare(strict_types=1);

namespace App\Application\DTOs;

use App\Application\Registration\DTOs\TermsAcceptanceDTO;

final readonly class CreateUserDTO
{
    public function __construct(
        public string $name,
        public string $email,
        public string $password,
        /** The public name (core#855): asked for when registering, optional for other callers */
        public ?string $displayName = null,
        /** Whether the person ticked that they accept the terms (core#1308) */
        public bool $acceptsTerms = false,
        /** What is kept of it, worked out by the server on registering: never read from the form */
        public ?TermsAcceptanceDTO $termsAcceptance = null,
    ) {}

    /**
     * @param  array{name: string, email: string, password: string, display_name?: string|null, accept_terms?: mixed}  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            name: $data['name'],
            email: $data['email'],
            password: $data['password'],
            displayName: $data['display_name'] ?? null,
            acceptsTerms: filter_var($data['accept_terms'] ?? false, FILTER_VALIDATE_BOOLEAN),
        );
    }

    public function withTermsAcceptance(?TermsAcceptanceDTO $acceptance): self
    {
        return new self($this->name, $this->email, $this->password, $this->displayName, $this->acceptsTerms, $acceptance);
    }
}
