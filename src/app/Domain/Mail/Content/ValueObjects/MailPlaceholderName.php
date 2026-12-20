<?php

declare(strict_types=1);

namespace App\Domain\Mail\Content\ValueObjects;

/**
 * The name of a placeholder an editable mail offers (core#1005), e.g. `name` or `renew_url`. In plain
 * text fields it is written `{{name}}`; in the rich text block it is a merge tag with that id.
 */
final readonly class MailPlaceholderName
{
    public const string PATTERN = '/^[a-z][a-z0-9_]{0,39}$/D';

    /** A marker in plain text; spaces inside the braces are allowed */
    public const string MARKER = '/\{\{\s*([a-z][a-z0-9_]*)\s*\}\}/';

    private function __construct(
        public string $value,
    ) {}

    public static function tryFrom(string $name): ?self
    {
        return preg_match(self::PATTERN, $name) === 1 ? new self($name) : null;
    }

    /**
     * The names of the markers in a text, each once, in order of first appearance.
     *
     * @return list<string>
     */
    public static function namesIn(string $text): array
    {
        preg_match_all(self::MARKER, $text, $matches);

        return array_values(array_unique($matches[1]));
    }
}
