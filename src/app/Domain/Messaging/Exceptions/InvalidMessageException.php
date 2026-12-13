<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Exceptions;

use DomainException;

/**
 * What was written cannot be kept: an empty or too long message, or a too long title. The field
 * says which input to point at.
 */
final class InvalidMessageException extends DomainException
{
    public const string BLANK_BODY = 'blank_body';

    public const string BODY_TOO_LONG = 'body_too_long';

    public const string TITLE_TOO_LONG = 'title_too_long';

    private function __construct(
        public readonly string $reason,
        public readonly string $field,
        public readonly ?int $limit = null,
    ) {
        parent::__construct($reason);
    }

    public static function blankBody(): self
    {
        return new self(self::BLANK_BODY, 'body');
    }

    public static function bodyTooLong(int $limit): self
    {
        return new self(self::BODY_TOO_LONG, 'body', $limit);
    }

    public static function titleTooLong(): self
    {
        return new self(self::TITLE_TOO_LONG, 'title');
    }
}
