<?php

declare(strict_types=1);

namespace App\Infrastructure\AccountDeletion;

use RuntimeException;

/** The mailer let go of a warning without sending it and without an error (core#1060): it does not count */
final class InactivityNoticeNotSentException extends RuntimeException {}
