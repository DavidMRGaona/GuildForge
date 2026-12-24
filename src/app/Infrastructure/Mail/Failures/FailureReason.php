<?php

declare(strict_types=1);

namespace App\Infrastructure\Mail\Failures;

/**
 * What a mail service says about a mail it did not send, as the mail log keeps it: its first line without
 * addresses, quoted user names nor anything that looks like a key.
 */
final class FailureReason
{
    private const int LENGTH = 500;

    /** Null when it says nothing. */
    public static function clean(string $answer): ?string
    {
        $reason = (string) preg_replace(
            ['/\S+@[\w.-]*\w/u', '/(username\s+)"[^"]*"/iu', '/(?=[A-Za-z_+\/=-]*\d)[\w+\/=-]{20,}/'],
            ['…', '$1"…"', '…'],
            trim((string) strtok($answer, "\r\n")),
        );

        return $reason === '' ? null : mb_substr($reason, 0, self::LENGTH);
    }

    /** The whole text, for the log. By bytes: a service may answer in any encoding. */
    public static function withoutAddresses(string $text): string
    {
        return (string) preg_replace('/[^\s<>]+@[^\s<>"\',;:()\[\]]+(?<!\.)/', '…', $text);
    }
}
