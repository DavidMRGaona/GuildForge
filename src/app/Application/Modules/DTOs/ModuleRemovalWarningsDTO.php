<?php

declare(strict_types=1);

namespace App\Application\Modules\DTOs;

use App\Application\Support\OneLineText;

/**
 * What a module leaves pending or takes with it, in its own words: plain text, always escaped when
 * drawn. "Not checked" is told apart from "nothing to say", also when only a part could be read.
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
     * @param  array<mixed>  $answer  A module's, checked rather than trusted: what is not a text, or cannot
     *                                be read, leaves the answer unchecked and keeps the texts that can
     */
    public static function of(array $answer): self
    {
        $texts = [];
        $checked = true;

        foreach ($answer as $text) {
            $line = is_string($text) ? OneLineText::of($text, self::MAX_LENGTH) : '';

            if ($line !== '') {
                $texts[] = $line;
            } elseif (! is_string($text) || trim($text) !== '') {
                $checked = false;
            }
        }

        return new self(array_slice($texts, 0, self::MAX_TEXTS), $checked);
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
