<?php

declare(strict_types=1);

namespace App\Domain\PersonalData\ValueObjects;

use InvalidArgumentException;

/**
 * Whose personal data is asked for (core#1055): an account, by its id read in lower case (with its
 * verified email, when the caller gives it, so rows a module kept under that address are found too),
 * or an address with no account, read without case or surrounding spaces. The address is personal
 * data itself: it never reaches a log or an exception message, and dumping the object hides it.
 */
final readonly class PersonalDataSubject
{
    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    private function __construct(
        private ?string $userId,
        private ?string $email,
    ) {}

    /**
     * @param  string|null  $verifiedEmail  the account's address, only once a link sent to it was followed
     */
    public static function forAccount(string $userId, #[\SensitiveParameter] ?string $verifiedEmail = null): self
    {
        $userId = strtolower($userId);

        if (preg_match(self::UUID_PATTERN, $userId) !== 1) {
            throw new InvalidArgumentException('A personal data subject account must be a UUID.');
        }

        return new self($userId, $verifiedEmail === null ? null : self::validEmail($verifiedEmail));
    }

    public static function forEmail(#[\SensitiveParameter] string $email): self
    {
        return new self(null, self::validEmail($email));
    }

    /** How sources compare a stored address with the subject's: no surrounding spaces, lower case */
    public static function normaliseEmail(#[\SensitiveParameter] string $email): string
    {
        return mb_strtolower(trim($email));
    }

    public function isAccount(): bool
    {
        return $this->userId !== null;
    }

    /** The account's id in lower case; null for an address with no account */
    public function userId(): ?string
    {
        return $this->userId;
    }

    /** Normalised; null for an account the caller gave no verified address for */
    public function email(): ?string
    {
        return $this->email;
    }

    public function matchesEmail(#[\SensitiveParameter] ?string $stored): bool
    {
        if ($this->email === null || $stored === null) {
            return false;
        }

        return self::normaliseEmail($stored) === $this->email;
    }

    /**
     * @return array<string, string|null>
     */
    public function __debugInfo(): array
    {
        return [
            'userId' => $this->userId,
            'email' => $this->email === null ? null : '[hidden]',
        ];
    }

    private static function validEmail(#[\SensitiveParameter] string $email): string
    {
        $email = self::normaliseEmail($email);

        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) === false) {
            // Never the value: it is somebody's address, or a typo of one
            throw new InvalidArgumentException('A personal data subject email must be an address.');
        }

        return $email;
    }
}
