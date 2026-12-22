<?php

declare(strict_types=1);

namespace App\Infrastructure\Mail\Ses;

/**
 * The only addresses a notice may send the site to: those of the notification service itself, in one of its
 * regions. The whole address is matched, never its host alone, so there is nothing left to read in two ways.
 */
final class SnsAddress
{
    private const string SERVICE = 'https://sns\.[a-z]{2}(?:-[a-z]+)+-\d+\.amazonaws\.com(?:\.cn)?';

    public static function isCertificate(string $url): bool
    {
        return preg_match('~\A'.self::SERVICE.'/[A-Za-z0-9_-]+\.pem\z~', $url) === 1;
    }

    public static function isConfirmation(string $url): bool
    {
        return preg_match('~\A'.self::SERVICE.'/\?Action=ConfirmSubscription&[!-\~]+\z~', $url) === 1;
    }
}
