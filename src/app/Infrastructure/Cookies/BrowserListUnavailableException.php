<?php

declare(strict_types=1);

namespace App\Infrastructure\Cookies;

use RuntimeException;

/**
 * What the site keeps in the browser cannot be listed whole now. The reason is a fixed word.
 *
 * @internal
 */
final class BrowserListUnavailableException extends RuntimeException
{
    /**
     * @param  list<string>  $modules
     */
    public function __construct(
        public readonly string $reason,
        public readonly array $modules = [],
        public readonly ?string $exceptionClass = null,
    ) {
        parent::__construct('What the site keeps in the browser cannot be listed: '.$reason);
    }
}
