<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Eloquent\Casts;

use BackedEnum;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Database\Eloquent\SerializesCastableAttributes;
use Illuminate\Database\Eloquent\Model;
use ValueError;

/**
 * An enum column that may hold a value this version does not know, written by a newer version before
 * going back to this one or by hand (core#1035): it reads as null instead of throwing, and stays as it
 * is in the table until somebody sets another one. Writing is as strict as Eloquent's own enum cast.
 *
 * Usage: TolerantEnumCast::class.':'.MenuVisibility::class. Whoever reads null decides what it means,
 * and it must fail closed where the column says who may see something.
 *
 * @implements CastsAttributes<BackedEnum|null, BackedEnum|string|int|null>
 */
final class TolerantEnumCast implements CastsAttributes, SerializesCastableAttributes
{
    /** Read by Eloquent: enums are plain values, never written back from its cache of cast objects. */
    public bool $withoutObjectCaching = true;

    /**
     * @param  class-string<BackedEnum>  $enum
     */
    public function __construct(private readonly string $enum) {}

    public function get(Model $model, string $key, mixed $value, array $attributes): ?BackedEnum
    {
        return is_string($value) || is_int($value) ? $this->enum::tryFrom($value) : null;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): string|int|null
    {
        if ($value === null) {
            return null;
        }

        if (! $value instanceof BackedEnum) {
            return $this->enum::from($value)->value;
        }

        if (! $value instanceof $this->enum) {
            throw new ValueError(sprintf('%s is not a case of %s.', $value::class, $this->enum));
        }

        return $value->value;
    }

    public function serialize(Model $model, string $key, mixed $value, array $attributes): string|int|null
    {
        return $value instanceof BackedEnum ? $value->value : null;
    }
}
