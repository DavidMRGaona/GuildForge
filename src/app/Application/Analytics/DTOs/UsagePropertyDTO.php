<?php

declare(strict_types=1);

namespace App\Application\Analytics\DTOs;

use App\Domain\Analytics\Enums\UsagePropertyType;
use App\Domain\Analytics\UsageEventRule;
use BackedEnum;

/**
 * A property a usage event may carry, with its type (core#943). Build it with the named
 * constructors; whatever a value does not fit is dropped when the event is recorded.
 */
final readonly class UsagePropertyDTO
{
    /**
     * @param  list<string>  $choices  the closed values of a `choice` property
     */
    private function __construct(
        public UsagePropertyType $type,
        public array $choices = [],
        public int $maxLength = UsageEventRule::MAX_VALUE_LENGTH,
    ) {}

    /**
     * One of these values (`[a-z0-9]` words joined by `-` or `_`, a final `+` allowed for a
     * range such as `21+`). A backed enum's cases may be
     * given as they are: their values count.
     *
     * @param  list<string|BackedEnum>|class-string<BackedEnum>  $choices
     */
    public static function choice(array|string $choices): self
    {
        if (is_string($choices)) {
            $choices = is_subclass_of($choices, BackedEnum::class) ? $choices::cases() : [];
        }

        return new self(UsagePropertyType::Choice, array_map(
            static fn (string|BackedEnum $choice): string => $choice instanceof BackedEnum ? (string) $choice->value : $choice,
            $choices,
        ));
    }

    /**
     * A count, sent as its bucket: `0`, `1`, `2-5`, `6-20` or `21+`.
     */
    public static function bucket(): self
    {
        return new self(UsagePropertyType::Bucket);
    }

    public static function boolean(): self
    {
        return new self(UsagePropertyType::Boolean);
    }

    /**
     * A short text, cut to $maxLength characters (50 at most). The core's own events only.
     */
    public static function text(int $maxLength = UsageEventRule::MAX_VALUE_LENGTH): self
    {
        return new self(UsagePropertyType::Text, maxLength: max(1, min($maxLength, UsageEventRule::MAX_VALUE_LENGTH)));
    }

    /**
     * A code name such as a panel resource. The core's own events only.
     */
    public static function key(): self
    {
        return new self(UsagePropertyType::Key);
    }

    /**
     * What the browser needs to check it.
     *
     * @return array{type: string, choices?: list<string>, maxLength?: int}
     */
    public function toBrowser(): array
    {
        return match ($this->type) {
            UsagePropertyType::Choice => ['type' => $this->type->value, 'choices' => $this->choices],
            UsagePropertyType::Text => ['type' => $this->type->value, 'maxLength' => $this->maxLength],
            default => ['type' => $this->type->value],
        };
    }
}
