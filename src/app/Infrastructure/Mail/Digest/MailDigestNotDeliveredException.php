<?php

declare(strict_types=1);

namespace App\Infrastructure\Mail\Digest;

use RuntimeException;

/**
 * The mailer let go of a digest without sending it and without an error, as it does when a listener
 * stops the mail (the quota is reached). Thrown so that its notices are kept (core#1112).
 */
final class MailDigestNotDeliveredException extends RuntimeException
{
    public static function stopped(): self
    {
        return new self('The daily mail digest was stopped before it was sent.');
    }
}
