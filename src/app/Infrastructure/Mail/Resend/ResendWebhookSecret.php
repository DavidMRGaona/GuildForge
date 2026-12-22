<?php

declare(strict_types=1);

namespace App\Infrastructure\Mail\Resend;

/**
 * The secret Resend signs its notices with, as its page gives it: `whsec_` and a key in base64. The package
 * decodes whatever it is given, so a mistyped one could end up as an empty key anybody can sign with.
 */
final class ResendWebhookSecret
{
    public const string SETTING = 'mail_resend_webhook_secret';

    private const string PREFIX = 'whsec_';

    private const int MINIMUM_BYTES = 16;

    public static function isUsable(#[\SensitiveParameter] string $secret): bool
    {
        if (! str_starts_with($secret, self::PREFIX)) {
            return false;
        }

        $key = base64_decode(substr($secret, strlen(self::PREFIX)), true);

        return is_string($key) && strlen($key) >= self::MINIMUM_BYTES;
    }
}
