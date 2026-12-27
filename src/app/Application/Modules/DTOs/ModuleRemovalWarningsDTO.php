<?php

declare(strict_types=1);

namespace App\Application\Modules\DTOs;

use App\Application\Support\OneLineText;

/**
 * What a module leaves pending or takes with it, in its own words: plain text, always escaped when
 * drawn. "Not checked" is told apart from "nothing to say".
 */
final readonly class ModuleRemovalWarningsDTO
{
    public const int MAX_TEXTS = 5;

    public const int MAX_LENGTH = 400;

    /**
     * @param  list<string>  $texts
     */
    private function __construct(
        public array $texts,
        public bool $checked,
    ) {}

    /**
     * @param  array<string>  $texts
     */
    public static function of(array $texts): self
    {
        $lines = array_filter(
            array_map(static fn (string $text): string => OneLineText::of($text, self::MAX_LENGTH), $texts),
            static fn (string $text): bool => $text !== '',
        );

        return new self(array_slice(array_values($lines), 0, self::MAX_TEXTS), checked: true);
    }

    public static function unchecked(): self
    {
        return new self([], checked: false);
    }

    /** Nothing to tell anybody before going on */
    public function isEmpty(): bool
    {
        return $this->checked && $this->texts === [];
    }
}
