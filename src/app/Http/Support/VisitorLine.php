<?php

declare(strict_types=1);

namespace App\Http\Support;

/**
 * Whom an address stands for in a rate limit: the address itself in IPv4, and in IPv6 its first 64
 * bits, since a single line is given that many addresses and could use a new one each time (core#1351).
 */
final class VisitorLine
{
    private const string MAPPED_IPV4_PREFIX = "\0\0\0\0\0\0\0\0\0\0\xff\xff";

    public static function of(?string $address): string
    {
        $bytes = $address === null || filter_var($address, FILTER_VALIDATE_IP) === false ? false : inet_pton($address);

        if ($bytes === false) {
            return 'unknown';
        }

        if (str_starts_with($bytes, self::MAPPED_IPV4_PREFIX) && strlen($bytes) === 16) {
            $bytes = substr($bytes, 12);
        }

        return strlen($bytes) === 4
            ? (string) inet_ntop($bytes)
            : inet_ntop(substr($bytes, 0, 8).str_repeat("\0", 8)).'/64';
    }
}
