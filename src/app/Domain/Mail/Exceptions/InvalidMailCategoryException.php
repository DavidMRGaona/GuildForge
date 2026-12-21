<?php

declare(strict_types=1);

namespace App\Domain\Mail\Exceptions;

use DomainException;

final class InvalidMailCategoryException extends DomainException
{
    public static function invalidKey(string $key): self
    {
        return new self(sprintf(
            'The mail category "%s" must be in the form "prefix.name", in lowercase letters, digits and hyphens (for example "game-tables.reminders").',
            $key,
        ));
    }

    public static function wrongPrefix(string $key, string $prefix): self
    {
        return new self(sprintf('The mail category "%s" must start with "%s.".', $key, $prefix));
    }

    public static function invalidIcon(string $key, string $icon): self
    {
        return new self(sprintf(
            'The icon "%s" of the mail category "%s" must be a Lucide icon name in lowercase letters, digits and hyphens (for example "calendar-check").',
            $icon,
            $key,
        ));
    }

    public static function withoutChannel(string $key): self
    {
        return new self(sprintf('The mail category "%s" must be sent by mail, shown on the site, or both.', $key));
    }

    public static function digestWithoutMail(string $key): self
    {
        return new self(sprintf('The mail category "%s" offers a daily digest, which needs mail.', $key));
    }

    public static function offByDefaultWithoutMail(string $key): self
    {
        return new self(sprintf('The mail category "%s" has its mail off by default, but it is never sent by mail.', $key));
    }

    public static function pushWithoutSite(string $key): self
    {
        return new self(sprintf('The mail category "%s" suggests push notifications, which need site notices.', $key));
    }

    public static function mandatoryWithoutReason(string $key): self
    {
        return new self(sprintf('The mandatory mail category "%s" needs the reason it is always sent.', $key));
    }
}
