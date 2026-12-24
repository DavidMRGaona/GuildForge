<?php

declare(strict_types=1);

namespace App\Domain\Legal\Exceptions;

use InvalidArgumentException;

/**
 * A piece of the privacy policy a module built is not valid (core#1278). The message names the field and the
 * rule, never the text, so whoever reads the pieces may show it to the module's author.
 */
final class InvalidPolicyPieceException extends InvalidArgumentException {}
