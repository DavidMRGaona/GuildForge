<?php

declare(strict_types=1);

namespace App\Domain\Messaging\ValueObjects;

use App\Domain\Messaging\Exceptions\InvalidMessageException;
use App\Domain\Messaging\MessagingRules;
use App\Domain\Text\LinkedPlainText;

/**
 * The optional title of a free conversation: one line of plain text, whitespace collapsed, at most
 * MessagingRules::MAX_TITLE_LENGTH characters.
 */
final readonly class ConversationTitle
{
    private function __construct(public string $value) {}

    /**
     * Null when nothing but whitespace was written: the conversation then goes without a title.
     *
     * @throws InvalidMessageException when it is too long
     */
    public static function fromInput(?string $input): ?self
    {
        if ($input === null) {
            return null;
        }

        $value = trim((string) preg_replace('/\s+/u', ' ', LinkedPlainText::withoutInvisible($input)));
        if ($value === '') {
            return null;
        }

        if (mb_strlen($value) > MessagingRules::MAX_TITLE_LENGTH) {
            throw InvalidMessageException::titleTooLong();
        }

        return new self($value);
    }

    /**
     * A title already stored: kept as it is.
     */
    public static function fromStored(string $value): self
    {
        return new self($value);
    }
}
