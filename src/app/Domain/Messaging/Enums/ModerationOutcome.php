<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Enums;

/**
 * How a decision of the moderation about somebody's private messages went (core#1317).
 */
enum ModerationOutcome
{
    /** Nothing was left to change: somebody answered before, or there is nobody to decide about */
    case NothingToDo;

    case Done;

    /** It stands, but its notice could not even wait in the queue: the person has to be told some other way */
    case DoneWithoutTelling;

    public static function of(bool $told): self
    {
        return $told ? self::Done : self::DoneWithoutTelling;
    }

    public function isDone(): bool
    {
        return $this !== self::NothingToDo;
    }
}
