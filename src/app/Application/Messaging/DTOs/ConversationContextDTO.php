<?php

declare(strict_types=1);

namespace App\Application\Messaging\DTOs;

use InvalidArgumentException;

/**
 * How one reader sees the thing a context conversation is about (core#905): a title and the link
 * to its page. The core normalises the link (a site path or https) and drops it otherwise.
 */
final readonly class ConversationContextDTO
{
    public const int TITLE_MAX_LENGTH = 160;

    public string $title;

    /**
     * @throws InvalidArgumentException When the title is empty.
     */
    public function __construct(
        string $title,
        public ?string $url = null,
    ) {
        $oneLine = trim((string) preg_replace(['/\s+/u', '/[\p{Cc}\p{Cf}]/u'], [' ', ''], $title));
        if ($oneLine === '') {
            throw new InvalidArgumentException('A conversation context needs a title.');
        }

        $this->title = mb_strlen($oneLine) > self::TITLE_MAX_LENGTH
            ? rtrim(mb_substr($oneLine, 0, self::TITLE_MAX_LENGTH - 1)).'…'
            : $oneLine;
    }
}
