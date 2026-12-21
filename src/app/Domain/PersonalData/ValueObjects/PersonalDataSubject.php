<?php

declare(strict_types=1);

namespace App\Domain\PersonalData\ValueObjects;

use InvalidArgumentException;
use LogicException;

/**
 * Whose personal data is asked for (core#1055): an account, by its id read in lower case (with its
 * verified email, when the caller gives it, so rows a module kept under that address are found too),
 * or an address with no account, read without case or surrounding spaces. The address is personal
 * data itself: it never reaches a log or an exception message, dumping the object hides it, and the
 * object refuses to be serialized, so it never lands in clear in a queue's payload or in failed jobs.
 * A queued job keeps the account id and the address as strings, implements ShouldBeEncrypted, and
 * builds the subject again in handle().
 */
final readonly class PersonalDataSubject
{
    /** Something before and after the last at sign, no control characters anywhere */
    private const string ADDRESS_PATTERN = '/^[^\p{Cc}]+@[^@\s\p{Cc}]+$/Du';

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
     * @return never
     */
    public function __serialize(): array
    {
        throw new LogicException('A personal data subject is never serialized: a queued job keeps its parts and implements ShouldBeEncrypted.');
    }

    /**
     * @param  array<mixed>  $data
     */
    public function __unserialize(array $data): void
    {
        throw new LogicException('A personal data subject is never unserialized.');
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

        // Only the shape: anything the site's own `email` rule took (international domains, a host with
        // no dot, a quoted local part) must still be a subject, or that account could not be erased
        if (preg_match(self::ADDRESS_PATTERN, $email) !== 1) {
            // Never the value: it is somebody's address, or a typo of one
            throw new InvalidArgumentException('A personal data subject email must be an address.');
        }

        return $email;
    }
}
