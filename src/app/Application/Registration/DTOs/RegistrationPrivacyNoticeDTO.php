<?php

declare(strict_types=1);

namespace App\Application\Registration\DTOs;

/**
 * What the registration form tells about the data it asks for (core#1308). It informs: nobody accepts it.
 */
final readonly class RegistrationPrivacyNoticeDTO
{
    public function __construct(
        /** Who is responsible for the data */
        public string $controller,
        /** Where to write about them; null when the site gives no address */
        public ?string $email,
        /** Whether the privacy policy can be linked: an unpublished one answers 404 */
        public bool $policyPublished,
    ) {}

    /**
     * @return array{controller: string, email: string|null, policyPublished: bool}
     */
    public function toArray(): array
    {
        return [
            'controller' => $this->controller,
            'email' => $this->email,
            'policyPublished' => $this->policyPublished,
        ];
    }
}
