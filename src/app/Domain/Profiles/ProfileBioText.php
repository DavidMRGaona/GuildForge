<?php

declare(strict_types=1);

namespace App\Domain\Profiles;

use App\Domain\Text\LinkedPlainText;

/**
 * The «Sobre mí» text of a profile, ready to draw without any HTML: plain text cut into lines, and
 * each line into text and links, with the rules of LinkedPlainText, cut to MAX_LENGTH.
 */
final class ProfileBioText
{
    /** Characters drawn at most, the limit of the bio in the profile editor */
    public const int MAX_LENGTH = 500;

    /**
     * Lines in order, each a list of segments. A blank line is an empty list; blank lines at the
     * start and end are dropped and a run of them counts as one. A segment is a link when `href`
     * is set, and its text is always what the owner wrote.
     *
     * @return list<list<array{text: string, href: string|null}>>
     */
    public static function lines(string $text): array
    {
        return LinkedPlainText::lines($text, self::MAX_LENGTH);
    }
}
