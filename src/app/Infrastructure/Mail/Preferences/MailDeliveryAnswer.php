<?php

declare(strict_types=1);

namespace App\Infrastructure\Mail\Preferences;

/**
 * What MailDeliveryCheck answers about one mail and one person.
 */
enum MailDeliveryAnswer
{
    /** It reaches the person. */
    case Deliver;
    /** The person does not want it: turned off, never turned on, paused or muted. */
    case Unwanted;
    /** Nobody knows, and the mail of its category is off by default (core#1071): never sent, but not refused either. */
    case Unknown;
}
