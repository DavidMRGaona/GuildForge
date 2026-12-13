<?php

declare(strict_types=1);

namespace App\Domain\Messaging\ValueObjects;

use App\Domain\Messaging\Exceptions\InvalidMessageException;
use App\Domain\Messaging\MessagingRules;
use App\Domain\Text\LinkedPlainText;

/**
 * The text of a private message: plain text, never HTML. Control characters (C0 and C1, line breaks
 * and tabs apart) and direction marks are dropped, spaces at the end of each line and at both ends
 * are trimmed, and at most two line breaks follow each other. It is drawn through LinkedPlainText,
 * which turns http and https addresses into links on the server.
 */
final readonly class MessageBody
{
    private function __construct(public string $text) {}

    /**
     * @param  int<1, max>  $maxLength  characters (code points) allowed: MessagingRules::MAX_BODY_LENGTH or what a context lowers it to
     *
     * @throws InvalidMessageException when nothing is left or it is too long
     */
    public static function fromInput(string $input, int $maxLength = MessagingRules::MAX_BODY_LENGTH): self
    {
        $text = LinkedPlainText::withoutInvisible($input);
        $text = (string) preg_replace('/[ \t]+$/mu', '', $text);
        $text = (string) preg_replace('/\n{3,}/u', "\n\n", $text);
        $text = trim($text);

        if ($text === '') {
            throw InvalidMessageException::blankBody();
        }

        $limit = min($maxLength, MessagingRules::MAX_BODY_LENGTH);
        if (mb_strlen($text) > $limit) {
            throw InvalidMessageException::bodyTooLong($limit);
        }

        return new self($text);
    }

    /**
     * Lines of text and links to draw.
     *
     * @return list<list<array{text: string, href: string|null}>>
     */
    public static function linesOf(string $stored): array
    {
        return LinkedPlainText::lines($stored, MessagingRules::MAX_BODY_LENGTH);
    }
}
