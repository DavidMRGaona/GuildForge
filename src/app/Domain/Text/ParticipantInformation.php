<?php

declare(strict_types=1);

namespace App\Domain\Text;

/**
 * «Información para los inscritos» of a record (core#1006): what changes for each event, game table,
 * campaign or tournament («trae la lista impresa», «aula 3, llama al timbre»), written by people
 * without panel permissions and sent with the record's mails. Plain text with links, never HTML,
 * with the rules of LinkedPlainText, and one maximum length for every module.
 */
final class ParticipantInformation
{
    /** Characters (code points) stored and drawn at most, a line break counting once */
    public const int MAX_LENGTH = 1000;

    /**
     * Blanks of any kind, Unicode spaces and invisible separators included (no-break and wide
     * spaces, zero-width space, word joiner, byte order mark): a text of only these draws nothing.
     * Livewire skips TrimStrings, so the panel can save one.
     */
    private const string BLANK_PATTERN = '/[\s\p{Z}\x{200B}\x{2060}\x{FEFF}]+/u';

    /**
     * Lines in order, each a list of segments, for a page or a mail. A blank line is an empty list;
     * blank lines at the start and end are dropped and a run of them counts as one. A segment is a
     * link when `href` is set, and its text is always what was written.
     *
     * @return list<list<array{text: string, href: string|null}>>
     */
    public static function lines(?string $text): array
    {
        if ($text === null || preg_replace(self::BLANK_PATTERN, '', LinkedPlainText::withoutInvisible($text)) === '') {
            return [];
        }

        return LinkedPlainText::lines($text, self::MAX_LENGTH);
    }

    /** Whether nothing would be drawn: no text, or only blanks (Unicode spaces too) and invisible characters */
    public static function isEmpty(?string $text): bool
    {
        return self::lines($text) === [];
    }

    /** The length the maximum is checked against: code points, with `\r\n` and `\r` as one line break */
    public static function length(string $text): int
    {
        return mb_strlen(str_replace(["\r\n", "\r"], "\n", $text));
    }
}
