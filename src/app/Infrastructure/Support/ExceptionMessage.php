<?php

declare(strict_types=1);

namespace App\Infrastructure\Support;

use Closure;
use Error;
use Exception;
use ReflectionProperty;
use Throwable;

/**
 * Changes what an exception says without making another one (core#1291): its class, code, file, line and
 * trace are what tells it apart, and whoever catches it asks for its class.
 */
final class ExceptionMessage
{
    /**
     * @param  Closure(string): string  $rewrite
     */
    public static function rewrite(Throwable $exception, Closure $rewrite): void
    {
        $message = $exception->getMessage();
        $rewritten = $rewrite($message);

        if ($rewritten !== $message) {
            new ReflectionProperty($exception instanceof Error ? Error::class : Exception::class, 'message')
                ->setValue($exception, $rewritten);
        }
    }

    /**
     * Its causes too: the log and `failed_jobs` write them all.
     *
     * @param  Closure(string): string  $rewrite
     */
    public static function rewriteAll(Throwable $exception, Closure $rewrite): void
    {
        for ($each = $exception; $each instanceof Throwable; $each = $each->getPrevious()) {
            self::rewrite($each, $rewrite);
        }
    }
}
