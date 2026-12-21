<?php

declare(strict_types=1);

namespace Tests\Support\PersonalData;

/**
 * Somebody a personal data test stores (core#1055): first and last name made of letters no real
 * name has, an address and a phone number, all new on every call, so finding any of them in a table
 * after an erasure can only mean it was left behind. The address is written as a person may type it,
 * with capitals and spaces around: store it as it comes, so a source that compares it with case or
 * spaces fails its tests.
 */
final readonly class PersonalDataPerson
{
    private function __construct(
        public string $firstName,
        public string $lastName,
        public string $email,
        public string $phone,
    ) {}

    public static function make(): self
    {
        $first = self::word();
        $last = self::word();

        return new self(
            $first,
            $last,
            ' '.$first.'.'.$last.'@Example.ORG ',
            '+34 6'.substr(str_pad((string) random_int(0, 99_999_999), 8, '0', STR_PAD_LEFT), 0, 8),
        );
    }

    /** The address as the core compares it: no spaces around, lower case */
    public function normalisedEmail(): string
    {
        return strtolower(trim($this->email));
    }

    /** First and last name, as a public name or a guest's name */
    public function name(): string
    {
        return $this->firstName.' '.$this->lastName;
    }

    /** The phone's digits, as found whatever way a module wrote the number */
    public function phoneDigits(): string
    {
        return substr((string) preg_replace('/\D/', '', $this->phone), -9);
    }

    private static function word(): string
    {
        $letters = 'bcdfghjklmnpqrstvwxz';
        $vowels = 'aeiou';
        $word = 'Q';

        for ($i = 0; $i < 4; $i++) {
            $word .= $vowels[random_int(0, 4)].$letters[random_int(0, 19)];
        }

        return $word;
    }
}
