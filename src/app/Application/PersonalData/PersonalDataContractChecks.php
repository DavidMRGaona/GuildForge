<?php

declare(strict_types=1);

namespace App\Application\PersonalData;

/**
 * @internal What the personal data DTOs and the reader check at run time (core#1055): a module may
 * pass anything, whatever its PHPDoc says, so the shapes are checked on values read as mixed.
 */
final class PersonalDataContractChecks
{
    /**
     * @param  class-string  $class
     */
    public static function isListOf(mixed $items, string $class): bool
    {
        return is_array($items) && array_is_list($items) && array_all($items, static fn (mixed $item): bool => $item instanceof $class);
    }

    /** A map of text labels to text values (an integer-like label becomes an int key in PHP) */
    public static function isTextMap(mixed $fields): bool
    {
        if (! is_array($fields)) {
            return false;
        }

        return array_all($fields, fn ($value, $label) => ! (! is_string($label) || trim($label) === '' || ! is_string($value)));
    }

    public static function hasNamedKeys(mixed $data): bool
    {
        return is_array($data) && array_all(array_keys($data), static fn (int|string $key): bool => is_string($key));
    }
}
