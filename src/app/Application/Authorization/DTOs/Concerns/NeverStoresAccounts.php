<?php

declare(strict_types=1);

namespace App\Application\Authorization\DTOs\Concerns;

use LogicException;

/**
 * For the answers of the member history that name accounts (core#1022): they are there only to work
 * out totals, so they refuse to be serialized or turned into JSON. A queued job asks again instead of
 * carrying what it read. Whoever uses it implements JsonSerializable and hides the ids in __debugInfo().
 */
trait NeverStoresAccounts
{
    /**
     * @return never
     */
    public function __serialize(): array
    {
        throw new LogicException('Which accounts were members is never stored: keep the totals.');
    }

    /**
     * @param  array<mixed>  $data
     */
    public function __unserialize(array $data): void
    {
        throw new LogicException('Which accounts were members is never stored: keep the totals.');
    }

    /**
     * @return never
     */
    public function jsonSerialize(): mixed
    {
        throw new LogicException('Which accounts were members is never stored: keep the totals.');
    }
}
