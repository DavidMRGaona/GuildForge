<?php

declare(strict_types=1);

namespace App\Domain\Analytics\Enums;

/**
 * Where a declared usage event may be sent from (core#943): the server's publisher, the browser's
 * `trackUsage()`, or both. Anything else from the other side is dropped.
 */
enum UsageEventSource: string
{
    case Server = 'server';
    case Browser = 'browser';
    case Both = 'both';

    public function allowsServer(): bool
    {
        return $this !== self::Browser;
    }

    public function allowsBrowser(): bool
    {
        return $this !== self::Server;
    }
}
