<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Requests;

use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;

/**
 * The fingerprint that stands for an address in the log of personal data requests (core#1059). It is
 * keyed, so nobody can work the address out from it by trying likely ones without the application key;
 * whoever knows the address finds what was done with it. Still personal data: it goes with its row.
 */
final readonly class AddressMark
{
    /** Its own domain for the HMAC key, so it is never the same value as another use of the application key */
    private const string KEY_DOMAIN = 'personal-data-request|';

    /**
     * @param  list<string>  $previousKeys  application keys used before, so entries made with them are still found
     */
    public function __construct(
        #[\SensitiveParameter] private string $key,
        #[\SensitiveParameter] private array $previousKeys = [],
    ) {}

    public function of(#[\SensitiveParameter] string $email): string
    {
        return self::with($this->key, $email);
    }

    /**
     * Every fingerprint the address may have in the log.
     *
     * @return non-empty-list<string>
     */
    public function everyOf(#[\SensitiveParameter] string $email): array
    {
        return [
            $this->of($email),
            ...array_map(static fn (string $key): string => self::with($key, $email), $this->previousKeys),
        ];
    }

    private static function with(#[\SensitiveParameter] string $key, #[\SensitiveParameter] string $email): string
    {
        return hash_hmac('sha256', PersonalDataSubject::normaliseEmail($email), self::KEY_DOMAIN.$key);
    }
}
