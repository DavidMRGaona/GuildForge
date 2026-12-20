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
     * Lines in order, each a list of segments, for a page or a mail. A blank line is an empty list;
     * blank lines at the start and end are dropped and a run of them counts as one. A segment is a
     * link when `href` is set, and its text is always what was written.
     *
     * @return list<list<array{text: string, href: string|null}>>
     */
    public static function lines(?string $text): array
    {
        return $text === null ? [] : LinkedPlainText::lines($text, self::MAX_LENGTH);
    }

    /** Whether nothing would be drawn: no text, or only blanks and invisible characters */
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
